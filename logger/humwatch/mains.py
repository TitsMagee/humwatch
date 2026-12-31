"""Mains hum picked up by the mic's lead: how strong it is, and levels without it.

A long or damp mic lead picks up 50 Hz and its multiples (60 Hz in some countries). It
is electrical, not sound, but it lands inside the hum band and raises the band's level.
Its frequencies are exact, so it can be taken out without touching what lies between.
"""

import numpy as np

from .spectrum import to_db

HALF_WIDTH_HZ = 1.5
# Sound close beside a line, used to judge how much under the line is sound rather than hum
SIDE_HZ = (2.0, 6.0)
# Summing bins counts the Hann window's spread of each tone. See Analyzer.
HANN_ENBW = 1.5


def _db(value):
    return float(to_db(value))


class MainsMeter:
    """Splits band spectra into mains lines and everything else, as power."""

    def __init__(self, mains_hz, freqs):
        freqs = np.asarray(freqs, dtype=float)
        self.lines = []
        self.rest = np.ones(len(freqs), dtype=bool)
        for hz in np.arange(mains_hz, freqs[-1] + HALF_WIDTH_HZ, mains_hz):
            distance = np.abs(freqs - hz)
            near = distance <= HALF_WIDTH_HZ
            side = (distance >= SIDE_HZ[0]) & (distance <= SIDE_HZ[1])
            if near.any() and side.any():
                self.lines.append((near, side))
                self.rest &= ~near

    def measure(self, power):
        """(mains power, everything else's power) for one spectrum, or arrays for a stack of them."""
        power = np.asarray(power, dtype=float)
        mains = np.zeros(power.shape[:-1])
        for near, side in self.lines:
            sound = near.sum() * np.median(power[..., side], axis=-1)
            mains = mains + np.maximum(power[..., near].sum(axis=-1) - sound, 0.0)
        return mains / HANN_ENBW, power[..., self.rest].sum(axis=-1) / HANN_ENBW

    def measure_db(self, spectra_db):
        """The same for spectra in dB, as dB."""
        mains, rest = self.measure(10 ** (np.asarray(spectra_db, dtype=float) / 10))
        return to_db(mains), to_db(rest)


class MainsFilter:
    """Corrects levels for pickup above its normal strength."""

    def __init__(self, cfg, freqs):
        section = cfg["mains"]
        self.meter = MainsMeter(float(section["hz"]), freqs)
        self.normal_db = float(section["normal_db"])
        self.off_level_drop_db = float(section["off_level_drop_db"])

    def over_db(self, mains_power):
        """How far the pickup stands above normal."""
        return _db(mains_power) - self.normal_db

    def correct(self, level, mains_power):
        """The level with the pickup brought back down to normal. It is never raised.

        Normal pickup is left in, so corrected levels stay on the same scale as the
        baseline and everything logged before. No reading can be below that normal
        pickup, which bounds the result when the hum changes partway through a minute.
        """
        normal = 10 ** (self.normal_db / 10)
        power = 10 ** (level / 10)
        extra = max(float(mains_power) - normal, 0.0)
        return _db(max(power - extra, min(power, normal)))


def spells(times, over_db, alert_db, block_minutes=15, max_gap_minutes=60):
    """Stretches of raised pickup, as (start, end, peak), from block medians so blips don't count."""
    times, over_db = np.asarray(times), np.asarray(over_db, dtype=float)
    found = []
    if not len(times):
        return found
    blocks = times // (block_minutes * 60)
    for block in np.unique(blocks):
        value = float(np.median(over_db[blocks == block]))
        if value < alert_db:
            continue
        start = int(block) * block_minutes * 60
        end = start + block_minutes * 60
        if found and start - found[-1][1] <= max_gap_minutes * 60:
            found[-1] = (found[-1][0], end, max(found[-1][2], value))
        else:
            found.append((start, end, value))
    return found
