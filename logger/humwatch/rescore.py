"""Judges stored minutes again with the current fingerprint, baseline and detector.

A minute's state is decided once, as it is logged. When the tone groups or the baseline
change, the minutes before that keep the old judgement: a stop missed then stays missed.
This replays the saved spectra through the same code the logger runs, so they read as
they would have if today's settings had been in place.
"""

from collections import Counter

from .detector import FAULT
from .service import MinuteProcessor


def rescore(cfg, store, freqs, baseline, since, until):
    """Return (rows, changes): new scoring for each minute from since up to until.

    The detector's window and the reference level look back, so the minutes before since
    are replayed first without being changed. Minutes whose spectrum has been pruned are
    fed in as they were stored, the way a restart does, and are not changed either.
    Faults stay faults. changes counts (old state, new state) pairs over the rows returned.
    """
    period = cfg["mic_period"]
    warm_up = since - float(cfg["detector"]["reference_days"]) * 86400
    times, matrix = store.spectra(period, warm_up)
    if len(times) and matrix.shape[1] != len(freqs):
        raise ValueError("the saved spectra were logged over a different band from the one configured")
    spectra = {int(t): spectrum for t, spectrum in zip(times, matrix)}

    processor = MinuteProcessor(cfg, freqs, baseline)
    # l90 is always the level as measured: the Pi never stores a corrected one
    rows = []
    changes = Counter()
    for t, l90, sub_l50, groups, state in store.minutes_between(period, warm_up, until):
        spectrum = spectra.get(t)
        fault = state == FAULT
        # groups_present is only stored for a usable, fault-free minute
        usable = groups is not None and not fault
        if usable and spectrum is None:
            processor.seed([(t, l90, groups, state)])
            continue
        scored = processor.score(
            t, spectrum if usable else None, l90 if usable else None, sub_l50, FAULT if fault else None
        )
        if t >= since and not fault:
            rows.append({"t": t, "mic_period": period, **scored})
            changes[(state, scored["state"])] += 1
    return rows, changes
