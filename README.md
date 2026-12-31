# HumWatch

A persistent low-frequency hum is hard to prove and hard to describe. HumWatch logs one around the clock with a Raspberry Pi and a USB measurement mic, works out when its source is running, and publishes the results to a website on ordinary cheap web hosting.

It was built by a resident living beside an industrial site. It may also help people near other constant sources of hum, such as data centres, but it has only been tested at that one site so far. See [What it can't tell you](#what-it-cant-tell-you).

**Status: early.** The logger and server code exist, but neither has run end to end on real hardware or hosting yet. The public page runs on sample data, and its sounds haven't yet been checked by ear on real speakers.

## What it does

- Measures the hum band every second, and each tone in the source's fingerprint every minute
- Tells a running source from a stopped one, using tones plus level
- Reports a faulty mic as a fault rather than as a quiet source
- Queues data on the Pi, so an internet outage loses nothing
- Optionally saves short clips of other sounds for a person to judge, behind a login

## What you need

- A Raspberry Pi 3B or newer
- A USB measurement mic with no automatic gain. Automatic gain compresses the very differences you're trying to measure.
- A weatherproof outdoor set-up for the mic, and somewhere dry for the Pi
- Web hosting with PHP 8.1+, MySQL or MariaDB and cron jobs

## Getting started

### Logger

```sh
cd logger
python3 -m venv venv
venv/bin/pip install -e .
cp config.example.json config.json   # then edit it
venv/bin/humwatch list-devices
venv/bin/humwatch check
venv/bin/humwatch run
```

`logger/deploy/humwatch.service` runs it as a service.

### Server

1. Create a database and load `server/schema.sql` into it.
2. Copy everything in `server/` except `public/` to a private folder called `humwatch` in your home directory, outside the web root.
3. Copy `server/public/` into your web root (`public_html` on cPanel).
4. Copy `site.example.json` to `site.json` in your web root and fill it in. `hiss_label` names a rhythmic hiss on the page, such as "the sifting hiss". Left empty, it's called "a rhythmic hiss".
5. Copy `config.example.php` to `config.php` in the private folder and fill it in. Set `public_data_dir` to the `data` folder in your web root, and `timezone` to the site's time zone, which decides day and night on the chart.
6. Add a cron job every 5 minutes: `php /home/ACCOUNT/humwatch/cron/rollup.php`

If your database was created before January 2027, run `server/migrations/2026-12-mains.sql` on it once, before copying the new server files, to add the mains hum columns.

If your database was created before November 2026, run `server/migrations/2026-11-hiss.sql` on it once, before updating the logger, to add the hiss columns.

To preview the page without any data, add `?demo=on` to its address. Replace `on` with `off`, `unknown`, `fault`, `stale` or `none` to see the other states, or `bare` to see the chart before there's a background to compare with.

### Tests

```sh
cd logger && venv/bin/pip install -e ".[dev]" && venv/bin/pytest
node --test server/tests/format.test.mjs
```

`server/tests/run.php` tests the server against an empty database. It wipes its tables, so it only runs when the database name contains `test`.

### Teaching it your site

The tones and baseline are specific to each site, and you need at least one stop you know about:

1. Log for a few days, noting when the source stops. Your own observation is what makes this trustworthy.
2. Write the stops in a CSV, one `start,end` per line, such as `2026-11-20T21:25,2026-11-20T22:13`.
3. Run `humwatch --config config.json baseline --stops stops.csv`, then `learn --stops stops.csv`, and add the tone groups to `config.json`.
4. After more confirmed stops, run `validate --stops stops.csv` to see how well the detector does. Only then set `detector.validated` to true.

You don't have to be there when a stop happens. Spectra are saved every minute for 120 days, so a baseline can be built later. `humwatch --config config.json find-stops --out stops.csv` lists stretches where the tones vanished and the level fell. Treat these as candidates and check them first: at the development site it found every confirmed stop, but also flagged two mornings when the source was still running.

Until there is a stop, `humwatch --config config.json interim-baseline` estimates a stand-in from the frequencies either side of each tone, using at least an hour of readings (a day or more is better). Restart the logger to use it. Readings are then marked provisional, the page says it is going by tones alone, and no level is given above the background. Leave out any tone that might come from something else, such as a heat pump, because this baseline can't rule it out. A baseline from real stops replaces it.

### Re-scoring after a change

Each minute is judged once, as it is logged, so changing the tone groups or the baseline leaves earlier minutes as they were judged. A stop missed then stays missed, and the page can't use it as background. To judge saved minutes again with the current settings:

```sh
humwatch --config config.json rescore --since 2026-11-30 --dry-run
humwatch --config config.json rescore --since 2026-11-30
```

The dry run shows how many minutes would change state. The real run sends the new scoring to the server and then updates the Pi. The server changes only the states, tones and excess of minutes it already holds, and its next rollup rebuilds the runs and the chart from the earliest re-scored minute. Measured levels don't change, unless mains hum is being subtracted (see below). Only minutes whose spectra are still saved can be re-scored, and faults stay faults. Restart the logger afterwards so its detector starts from the new states. Running it again is harmless. The server needs `api/rescore.php` and the updated `lib/` files first.

### Marking a mic fault afterwards

Obvious faults are caught as they happen, but a failing mic can also give readings that look normal. If you find out later, mark that time as a fault:

```sh
humwatch --config config.json mark-fault --from 2026-11-30T02:00 --until 2026-11-30T23:00 --dry-run
humwatch --config config.json mark-fault --from 2026-11-30T02:00 --until 2026-11-30T23:00
```

It marks the server first and then the Pi. The page's runs, chart and records then leave those minutes out, and so do `learn`, `baseline` and `rescore`. Afterwards run `rescore` from the start of the fault, because the minutes after it were judged using the faulty ones, and restart the logger. The server needs `api/mark-fault.php` and the updated `lib/` files first.

To undo it, use `unmark-fault` with the same `--from` and `--until`, or part of that range. Faults the logger caught itself stay. The minutes read as unknown until you run `rescore` from the start of the range, so do that next, then restart the logger. The server needs `api/unmark-fault.php` first.

### Mains hum on the mic's cable

A long, damp or damaged mic cable picks up electrical hum at 50 Hz and its multiples (60 Hz in some countries). It isn't sound, but it raises the measured level and can hide a stop. To see how strong it is and when it has risen:

```sh
humwatch --config config.json mains --days 30
```

To subtract it, set `mains.enabled` to true in `config.json`, and `mains.normal_db` to the strength on days when the cable was sound. Do a `rescore --dry-run`, then `rescore`, then restart the logger. Only hum above that normal strength is subtracted, so levels still compare with older ones. The Pi keeps the levels as measured, so you can change your mind: turn it off and run `rescore` again. The page says when a level has been corrected.

**Don't use it if your source makes tones at exact multiples of the mains frequency**, as transformers do. It can't tell those from pickup.

It also can't rescue a mic that drops out. The review page lists raised hum and dropouts from the last 30 days, and `alert_email` in `config.php` sends a warning when either starts. If they follow wet weather, check the cable's connections.

### Changing the hum band

The band's width decides every level, so readings over a different band don't compare, and a baseline only fits the band it was built over. A logger refuses a baseline from another band and stays at unknown until it has one. To change `analysis.band_hz`:

1. Set the new `band_hz` and a new `mic_period` in `config.json`, and restart the logger. The page keeps showing the earlier mic period's figures, labelled, until the new one can be compared with the background. The trend chart switches straight away, showing the new microphone's level on its own until there's a background to set it against.
2. Build a baseline for the new band, with `interim-baseline` after a day or so, or `baseline --stops` once there's a stop logged on the new band.
3. Run `learn` and add tone groups for the new frequencies, such as those between 260 and 450 Hz.

### Adding older readings

If you logged readings before using HumWatch, convert them to a file with one JSON row per minute, in the same form as the logger's minute rows, under their own `mic_period`. Then send them, before live logging starts, because the server rolls minutes up in order:

```sh
humwatch --config config.json send-archive old-readings.jsonl
```

If it stops partway, it tells you the `--skip` value to resume from. Add a `history_note` to `site.json` saying where the readings came from. Rows must be under 400 days old.

## What it can't tell you

Read this before publishing anything:

- **Levels aren't dB(A) and aren't certified.** They are unweighted, and uncalibrated unless you have measured the mic's offset. They are no substitute for a professional survey.
- **It doesn't work out what caused a sound.** It finds tones that come and go together. You have to establish where they come from.
- **A source that rarely stops is a problem.** The proper baseline needs a stop, which a data centre may never give you. `interim-baseline` is a stand-in (see below), but it is less well tested and cannot say how much louder the source makes things.
- **It says nothing about health effects.** Don't let your site imply it does.

## Publishing responsibly

Laws on defamation, privacy and recording differ by country, and this isn't legal advice. As a minimum:

- Publish what you measured, not who is to blame.
- Audio clips can capture voices, which may be personal data and may be restricted where you live. Clips are off by default. If you turn them on, keep them private and short-lived, and take advice first.
- Check what your site reveals about your address, including the domain's registration details.

## Licence

[MIT](LICENSE)
