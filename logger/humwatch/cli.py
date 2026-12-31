"""Command line entry point."""

import argparse
import json
import logging
import signal
import sys
import time
from collections import Counter
from datetime import datetime

import numpy as np

from . import calibration, health, learn
from .config import load
from .fingerprint import ToneMeter, load_baseline, save_baseline
from .mains import MainsFilter, MainsMeter, spells
from .spectrum import Analyzer
from .store import Store


def _run(cfg, args):
    from .service import Service

    service = Service(cfg)
    signal.signal(signal.SIGTERM, service.stop)
    signal.signal(signal.SIGINT, service.stop)
    service.run()


def _devices(cfg, args):
    from .capture import list_devices

    print(list_devices())


def _check(cfg, args):
    print(f"Mic period: {cfg['mic_period']}")
    print(f"Tone groups: {cfg['fingerprint']['tone_groups'] or 'none yet'}")
    print(f"Calibrated levels: {'yes' if cfg['calibration']['spl_offset_db'] is not None else 'no, relative only'}")
    path = cfg["calibration"]["file"]
    if path:
        with open(path, encoding="utf-8", errors="replace") as handle:
            freqs, db, sensitivity = calibration.parse(handle.read())
        print(f"Calibration file: {freqs[0]:g}-{freqs[-1]:g} Hz, {len(freqs)} points")
        print(f"  At 30 Hz: {np.interp(30, freqs, db):+.2f} dB, at 100 Hz: {np.interp(100, freqs, db):+.2f} dB")
        print(f"  Sensitivity line: {sensitivity if sensitivity is not None else 'none found'}")
        if freqs[0] > cfg["analysis"]["band_hz"][0]:
            print("  WARNING: file does not reach the bottom of the band; the end value is held")


def _learn(cfg, args):
    stops = learn.read_windows(args.stops)
    store = Store(cfg["paths"]["data_dir"])
    times, spectra = store.spectra(cfg["mic_period"])
    if not len(times):
        sys.exit("No logged spectra for this mic period yet")
    freqs = Analyzer(cfg).band_freqs
    groups, stats = learn.learn_groups(freqs, times, spectra, stops, cfg["fingerprint"]["prominence_db"])
    for low, run_fraction, stop_fraction in stats:
        print(f"{low:6.1f} Hz  running {run_fraction:6.1%}  stopped {stop_fraction:6.1%}")
    print(json.dumps({"tone_groups": groups}))


def _baseline(cfg, args):
    stops = learn.read_windows(args.stops)
    store = Store(cfg["paths"]["data_dir"])
    times, spectra = store.spectra(cfg["mic_period"])
    if not len(times):
        sys.exit("No logged spectra for this mic period yet")
    minutes = store.minutes_between(cfg["mic_period"], times[0], times[-1] + 60)
    freqs = Analyzer(cfg).band_freqs
    if cfg["mains"]["enabled"]:
        minutes = _without_extra_mains(cfg, freqs, times, spectra, minutes)
    baseline = learn.build_baseline(cfg["mic_period"], freqs, times, spectra, minutes, stops)
    save_baseline(cfg["paths"]["baseline"], baseline)
    print(f"Saved baseline: band L90 {baseline.band_l90_db:.1f} dB")


def _without_extra_mains(cfg, freqs, times, spectra, minutes):
    """The same minute rows with their levels corrected, as the logger publishes them."""
    mains = MainsFilter(cfg, freqs)
    lines = {}
    for start in range(0, len(times), learn.CHUNK_MINUTES):
        part = slice(start, start + learn.CHUNK_MINUTES)
        powers, _ = mains.meter.measure(10 ** (spectra[part] / 10))
        lines.update(zip(times[part].tolist(), powers))
    return [
        (row[0], mains.correct(row[1], lines[row[0]]), *row[2:]) if row[1] is not None and row[0] in lines else row
        for row in minutes
    ]


def _mains(cfg, args):
    freqs = Analyzer(cfg).band_freqs
    meter = MainsMeter(float(cfg["mains"]["hz"]), freqs)
    store = Store(cfg["paths"]["data_dir"])
    times, levels = [], []
    for part, spectra in store.iter_spectra(cfg["mic_period"], len(freqs), time.time() - args.days * 86400):
        times.append(part)
        levels.append(meter.measure_db(spectra)[0])
    if not times:
        sys.exit("No logged spectra for this mic period yet")
    times, levels = np.concatenate(times), np.concatenate(levels)
    measured = float(np.median(levels))
    normal = cfg["mains"]["normal_db"]
    print(f"Mains hum over {len(times)} minutes: median {measured:.1f} dB, "
          f"middle 90% {np.percentile(levels, 5):.1f} to {np.percentile(levels, 95):.1f} dB")
    if normal is None:
        normal = round(measured, 1)
        print(f'No mains.normal_db set. If the lead was sound for most of this time, use "normal_db": {normal}')
    print(f"Spells {args.alert_db:g} dB or more above normal ({normal:g} dB):")
    print("start,end,peak_db_above_normal")
    for start, end, peak in spells(times, levels - normal, args.alert_db):
        print(f"{_clock(start)},{_clock(end)},{peak:.1f}")


def _interim_baseline(cfg, args):
    existing = load_baseline(cfg["paths"]["baseline"], cfg["mic_period"])
    if existing is not None and not existing.interim:
        sys.exit("This mic period already has a baseline from real stops: not replacing it")
    store = Store(cfg["paths"]["data_dir"])
    times, spectra = store.spectra(cfg["mic_period"], time.time() - args.days * 86400)
    if not len(times):
        sys.exit("No logged spectra for this mic period yet")
    minutes = store.minutes_between(cfg["mic_period"], times[0], times[-1] + 60)
    baseline = learn.build_interim_baseline(cfg["mic_period"], Analyzer(cfg).band_freqs, times, spectra, minutes)
    save_baseline(cfg["paths"]["baseline"], baseline)
    print(f"Saved interim baseline from {len(times)} minutes. Restart the logger to use it.")


def _clock(t):
    return datetime.fromtimestamp(t).astimezone().strftime("%Y-%m-%dT%H:%M")


def _print_tone_summary(tone_groups, shown, counts, max_groups):
    """Show how often each group stands out, so a tone that never leaves is easy to spot."""
    if not len(counts):
        return
    print(f"Tone groups seen per minute: min {counts.min()}, median {np.median(counts):g}, max {counts.max()}")
    print(f"Minutes with {max_groups} or fewer (counted as quiet): {int((counts <= max_groups).sum())}")
    print("Share of minutes each group stands out:")
    for (low, high), share in zip(tone_groups, shown.mean(axis=0)):
        print(f"  {low:g}-{high:g} Hz: {share:.0%}")
    print()


def _find_stops(cfg, args):
    store = Store(cfg["paths"]["data_dir"])
    times, spectra = store.spectra(cfg["mic_period"], time.time() - args.days * 86400)
    if not len(times):
        sys.exit("No logged spectra for this mic period yet")
    usable = {
        row[0]: row[1]
        for row in store.minutes_between(cfg["mic_period"], times[0], times[-1] + 60)
        if row[1] is not None and row[4] != "fault"
    }
    keep = np.array([int(t) in usable for t in times], dtype=bool)
    times, spectra = times[keep], spectra[keep]
    freqs = Analyzer(cfg).band_freqs
    meter = ToneMeter(cfg, freqs)
    prominence = learn.prominences(meter, spectra)
    shown = prominence >= meter.prominence_db
    groups = shown.sum(axis=1)
    levels = [usable[int(t)] for t in times]
    if args.dump:
        with open(args.dump, "w", encoding="utf-8") as handle:
            names = [f"{low:g}-{high:g}Hz" for low, high in meter.groups]
            handle.write("time,level,groups_seen," + ",".join(names) + "\n")
            for t, level, count, row in zip(times, levels, groups, prominence):
                cells = ",".join("" if np.isnan(p) else f"{p:.1f}" for p in row)
                handle.write(f"{_clock(t)},{level:.1f},{count},{cells}\n")
        print(f"Wrote {len(times)} minutes to {args.dump}")
    _print_tone_summary(meter.groups, shown, groups, args.max_groups)
    found = learn.find_stops(
        times,
        groups,
        levels,
        max_groups=args.max_groups,
        min_minutes=args.min_minutes,
        level_drop_db=args.level_drop,
    )
    if not found:
        print(f"No stretches found in {len(times)} minutes")
    print("start,end,minutes,level_drop_db,groups_around,groups_during,other_lines,verdict")
    for stop in found:
        inside = (times >= stop["start"]) & (times < stop["end"])
        lines = learn.other_lines(freqs, np.median(spectra[inside], axis=0), cfg["fingerprint"]["tone_groups"])
        print(
            f"{_clock(stop['start'])},{_clock(stop['end'])},{stop['minutes']},{stop['level_drop']},"
            f"{stop['groups_around']},{stop['groups_during']},{lines},{stop['verdict']}"
        )
    if args.out:
        # The minutes either side of a stop are a mix of running and stopped
        with open(args.out, "w", encoding="utf-8") as handle:
            for stop in found:
                if stop["verdict"] == "likely":
                    handle.write(f"{_clock(stop['start'] + 180)},{_clock(stop['end'] - 180)}\n")


def _validate(cfg, args):
    stops = learn.read_windows(args.stops)
    store = Store(cfg["paths"]["data_dir"])
    minutes = store.minutes_between(cfg["mic_period"], 0, 2**62)
    print(json.dumps(learn.validate(minutes, stops), indent=2))


def _when(text):
    """An ISO date or time, local unless it says otherwise, as Unix seconds."""
    return datetime.fromisoformat(text).astimezone().timestamp()


def _rescore(cfg, args):
    from .rescore import rescore
    from .uploader import Uploader

    freqs = Analyzer(cfg).band_freqs
    baseline = load_baseline(cfg["paths"]["baseline"], cfg["mic_period"], freqs)
    if baseline is None:
        sys.exit("No baseline for this mic period: there is nothing to score against")
    since = _when(args.since)
    until = _when(args.until) if args.until else time.time()
    store = Store(cfg["paths"]["data_dir"])
    try:
        rows, changes = rescore(cfg, store, freqs, baseline, since, until)
    except ValueError as exc:
        sys.exit(str(exc))
    if not rows:
        sys.exit("No minutes with saved spectra in that range")

    print(f"Re-scored {len(rows)} minutes, {_clock(rows[0]['t'])} to {_clock(rows[-1]['t'])}")
    for (old, new), count in sorted(changes.items(), key=lambda item: -item[1]):
        print(f"  {old:>7} -> {new:<7} {count}")
    if args.dry_run:
        print("Dry run: nothing changed")
        return

    if args.local_only or not cfg["upload"]["url"]:
        print("Not sending to the server")
    else:
        try:
            print(f"Sent {Uploader(cfg).send_rescored(rows)} minutes to the server")
        except RuntimeError as exc:
            sys.exit(f"{exc}. Nothing was changed on the Pi; run the same command again.")
    store.restate(rows)
    print("Updated the Pi's minutes. Restart the logger so its detector starts from the new states.")


def _mark_fault(cfg, args):
    from .uploader import Uploader

    start, end = _when(args.since), _when(args.until)
    if not start < end <= time.time():
        sys.exit("--from must be before --until, and neither can be in the future")
    store = Store(cfg["paths"]["data_dir"])
    states = Counter(row[4] for row in store.minutes_between(cfg["mic_period"], start, end))
    if not states:
        sys.exit("No logged minutes for this mic period in that range")
    print(f"{sum(states.values())} minutes, {_clock(start)} up to {_clock(end)}")
    for state, count in states.most_common():
        print(f"  {state:>7} -> fault   {count}" if state != "fault" else f"  already fault      {count}")
    if args.dry_run:
        print("Dry run: nothing changed")
        return

    if args.local_only or not cfg["upload"]["url"]:
        print("Not sending to the server")
    else:
        # The uploader would send these afterwards and overwrite the fault
        queued = store.queued_minutes_between(start, end)
        if queued:
            sys.exit(f"{queued} of these minutes are still waiting to be sent. Try again once they have gone.")
        try:
            Uploader(cfg).send_fault(cfg["mic_period"], start, end)
        except RuntimeError as exc:
            sys.exit(f"{exc}. Nothing was changed on the Pi; run the same command again.")
        print("Marked on the server")
    print(f"Marked {store.mark_fault(cfg['mic_period'], start, end)} minutes on the Pi.")
    print("Now run rescore from the start of the fault, then restart the logger.")


def _unmark_fault(cfg, args):
    from .uploader import Uploader

    start, end = _when(args.since), _when(args.until)
    if not start < end:
        sys.exit("--from must be before --until")
    store = Store(cfg["paths"]["data_dir"])
    period = cfg["mic_period"]
    faults = {row[0]: row[1] for row in store.minutes_between(period, start, end) if row[4] == "fault"}
    if not faults:
        sys.exit("No faulty minutes for this mic period in that range")
    if args.local_only or not cfg["upload"]["url"]:
        # With no server to say which were marked by hand, leave any the level alone shows were real
        print("Not asking the server: going by level alone")
        baseline = load_baseline(cfg["paths"]["baseline"], period)
        times = [t for t, l90 in faults.items() if l90 is not None and not health.level_fault(cfg, l90, baseline)]
    else:
        try:
            readable = set(Uploader(cfg).send_unmark(period, start, end, args.dry_run))
        except RuntimeError as exc:
            sys.exit(f"{exc}. Nothing was changed on the Pi; run the same command again.")
        times = [t for t in faults if t in readable]
    print(f"{len(faults)} faulty minutes, {_clock(start)} up to {_clock(end)}")
    print(f"  marked by hand, to undo       {len(times)}")
    print(f"  caught by the logger, to keep {len(faults) - len(times)}")
    if args.dry_run:
        print("Dry run: nothing changed")
        return
    print(f"Unmarked {store.unmark_fault(period, times)} minutes on the Pi.")
    print("They read 'unknown' until you run rescore from the start of the range. Then restart the logger.")


def _send_archive(cfg, args):
    from .uploader import Uploader

    if not cfg["upload"]["url"]:
        sys.exit("upload.url is not set")
    print(f"Sent {Uploader(cfg).send_archive(args.file, args.skip)} rows")


def main(argv=None):
    parser = argparse.ArgumentParser(prog="humwatch")
    parser.add_argument("--config", default="config.json")
    parser.add_argument("-v", "--verbose", action="store_true")
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("run", help="log continuously").set_defaults(func=_run)
    commands.add_parser("list-devices", help="show audio inputs").set_defaults(func=_devices)
    commands.add_parser("check", help="show config and calibration file").set_defaults(func=_check)
    for name, func, text in (
        ("learn", _learn, "find tone groups from known stops"),
        ("baseline", _baseline, "build the stopped baseline from known stops"),
        ("validate", _validate, "score logged states against known stops"),
    ):
        sub = commands.add_parser(name, help=text)
        sub.add_argument("--stops", required=True, help="CSV of start,end ISO times")
        sub.set_defaults(func=func)

    interim = commands.add_parser("interim-baseline", help="estimate a stand-in baseline with the source running")
    interim.add_argument("--days", type=float, default=7, help="how far back to look")
    interim.set_defaults(func=_interim_baseline)

    stops = commands.add_parser("find-stops", help="list likely stops from the saved spectra")
    stops.add_argument("--days", type=float, default=30, help="how far back to look")
    stops.add_argument("--out", help="write likely stops here, as a CSV for the baseline command")
    stops.add_argument("--dump", help="write every minute's level and per-group tone prominence here")
    stops.add_argument("--max-groups", type=int, default=1, help="a minute is quiet with this many groups or fewer")
    stops.add_argument("--min-minutes", type=int, default=20, help="shortest stretch to report")
    stops.add_argument("--level-drop", type=float, default=3.0, help="level fall (dB) needed for 'likely'")
    stops.set_defaults(func=_find_stops)

    again = commands.add_parser("rescore", help="judge saved minutes again with the current tone groups and baseline")
    again.add_argument("--since", required=True, help="first minute to change, as an ISO date or time")
    again.add_argument("--until", help="stop before this ISO time (default: now)")
    again.add_argument("--dry-run", action="store_true", help="only show what would change")
    again.add_argument("--local-only", action="store_true", help="change the Pi's minutes but not the server's")
    again.set_defaults(func=_rescore)

    fault = commands.add_parser("mark-fault", help="mark past minutes as a mic fault")
    fault.add_argument("--from", dest="since", required=True, help="first faulty minute, as an ISO date or time")
    fault.add_argument("--until", required=True, help="ISO time the mic was working again")
    fault.add_argument("--dry-run", action="store_true", help="only show what would change")
    fault.add_argument("--local-only", action="store_true", help="change the Pi's minutes but not the server's")
    fault.set_defaults(func=_mark_fault)

    unmark = commands.add_parser("unmark-fault", help="undo mark-fault, keeping faults the logger caught itself")
    unmark.add_argument("--from", dest="since", required=True, help="first minute to undo, as an ISO date or time")
    unmark.add_argument("--until", required=True, help="stop before this ISO time")
    unmark.add_argument("--dry-run", action="store_true", help="only show what would change")
    unmark.add_argument("--local-only", action="store_true", help="change the Pi's minutes but not the server's")
    unmark.set_defaults(func=_unmark_fault)

    mains = commands.add_parser("mains", help="measure mains hum picked up by the mic lead, and list when it rose")
    mains.add_argument("--days", type=float, default=30, help="how far back to look")
    mains.add_argument("--alert-db", type=float, default=2.5, help="list spells this far above normal")
    mains.set_defaults(func=_mains)

    archive = commands.add_parser("send-archive", help="upload older readings from a JSON lines file")
    archive.add_argument("file")
    archive.add_argument("--skip", type=int, default=0, help="lines already sent")
    archive.set_defaults(func=_send_archive)

    args = parser.parse_args(argv)
    logging.basicConfig(
        level=logging.DEBUG if args.verbose else logging.INFO,
        format="%(asctime)s %(levelname)s %(message)s",
    )
    args.func(load(args.config), args)


if __name__ == "__main__":
    main()
