"""Measures each tone group against the stopped baseline and its neighbours."""

import json
from dataclasses import dataclass
from pathlib import Path

import numpy as np

from .spectrum import to_db

NEIGHBOUR_HZ = 20.0
GUARD_HZ = 3.0
# Tones wander a little between the 0.5 Hz bins, so groups read slightly wider
SEARCH_MARGIN_HZ = 1.5


@dataclass
class Baseline:
    mic_period: str
    captured_at: int
    freqs: np.ndarray
    spectrum_db: np.ndarray
    band_l90_db: float
    sub_db: float
    # Estimated from the source running, not measured during a stop
    interim: bool = False


def load_baseline(path, mic_period, freqs=None):
    """The baseline for this mic period and band, or None.

    A baseline from another period is refused: its levels mean nothing now. So is
    one captured over a different band, as its spectrum and level don't line up.
    """
    path = Path(path)
    if not path.exists():
        return None
    with open(path, encoding="utf-8") as handle:
        raw = json.load(handle)
    if raw.get("mic_period") != mic_period:
        return None
    if freqs is not None and not np.array_equal(np.asarray(raw["freqs"], dtype=float), np.asarray(freqs, dtype=float)):
        return None
    return Baseline(
        mic_period=raw["mic_period"],
        captured_at=int(raw["captured_at"]),
        freqs=np.array(raw["freqs"], dtype=float),
        spectrum_db=np.array(raw["spectrum_db"], dtype=float),
        band_l90_db=float(raw["band_l90_db"]),
        sub_db=float(raw["sub_db"]),
        interim=bool(raw.get("interim", False)),
    )


def save_baseline(path, baseline):
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    temp = path.with_suffix(".tmp")
    with open(temp, "w", encoding="utf-8") as handle:
        json.dump(
            {
                "mic_period": baseline.mic_period,
                "captured_at": baseline.captured_at,
                "freqs": [float(f) for f in baseline.freqs],
                "spectrum_db": [round(float(v), 2) for v in baseline.spectrum_db],
                "band_l90_db": round(baseline.band_l90_db, 2),
                "sub_db": round(baseline.sub_db, 2),
                "interim": baseline.interim,
            },
            handle,
        )
    temp.replace(path)


class ToneMeter:
    def __init__(self, cfg, freqs, baseline=None):
        section = cfg["fingerprint"]
        self.freqs = np.asarray(freqs)
        self.groups = [tuple(group) for group in section["tone_groups"]]
        self.excess_db = float(section["excess_db"])
        self.prominence_db = float(section["prominence_db"])
        self.interference = []
        for source in section["interference"]:
            markers = [
                np.flatnonzero((self.freqs >= low) & (self.freqs <= high)) for low, high in source["marker_hz"]
            ]
            ignored = {
                group
                for group in self.groups
                if any(low <= group[1] and group[0] <= high for low, high in source["ignore_hz"])
            }
            self.interference.append((markers, int(source["min_markers"]), float(source["prominence_db"]), ignored))
        self.baseline = baseline
        if baseline is not None and len(baseline.freqs) != len(self.freqs):
            raise ValueError("baseline was captured with a different band or sample rate")

    def _peak(self, spectrum_db, bins):
        """The strongest of these bins, and how far it stands above its neighbours (None if it has none)."""
        peak = int(bins[np.argmax(spectrum_db[bins])])
        distance = np.abs(self.freqs - self.freqs[peak])
        around = spectrum_db[(distance <= NEIGHBOUR_HZ) & (distance > GUARD_HZ)]
        return peak, float(spectrum_db[peak]) - float(np.median(around)) if around.size else None

    def _ignored_groups(self, spectrum_db):
        """Tone groups another source, such as church bells, could be making in this minute.

        It is recognised by tones of its own that the monitored source doesn't make.
        """
        ignored = set()
        for markers, needed, prominence_db, groups in self.interference:
            found = 0
            for bins in markers:
                _, prominence = self._peak(spectrum_db, bins)
                found += prominence is not None and prominence >= prominence_db
            if found >= needed:
                ignored |= groups
        return ignored

    def measure(self, spectrum_db):
        """One entry per tone group for a minute's median spectrum in dB."""
        ignored = self._ignored_groups(spectrum_db)
        tones = []
        for low, high in self.groups:
            inside = np.flatnonzero(
                (self.freqs >= low - SEARCH_MARGIN_HZ) & (self.freqs <= high + SEARCH_MARGIN_HZ)
            )
            peak, prominence = self._peak(spectrum_db, inside)
            freq = float(self.freqs[peak])
            level = float(spectrum_db[peak])

            excess = None
            if self.baseline is not None:
                excess = level - float(self.baseline.spectrum_db[inside].max())

            # Excess alone also fires when everything is louder (wind, traffic), and
            # prominence alone fired on a dead mic, so a tone needs both. With no
            # baseline nothing counts as present.
            present = (
                (low, high) not in ignored
                and excess is not None
                and prominence is not None
                and excess >= self.excess_db
                and prominence >= self.prominence_db
            )
            tones.append(
                {
                    "low": low,
                    "high": high,
                    "hz": freq,
                    "db": round(level, 1),
                    "excess": None if excess is None else round(excess, 1),
                    "prominence": None if prominence is None else round(prominence, 1),
                    "present": bool(present),
                }
            )
        return tones


def median_spectrum_db(power_frames):
    """Median across a minute: keeps a steady hum, drops passing sounds."""
    return to_db(np.median(np.stack(power_frames), axis=0))
