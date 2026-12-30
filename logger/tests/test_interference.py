import copy

import numpy as np
import pytest

from humwatch.config import ConfigError, validate
from humwatch.detector import OFF, ON
from humwatch.fingerprint import Baseline, ToneMeter
from humwatch.service import MinuteProcessor
from humwatch.spectrum import Analyzer

MILL = (67.0, 129.0)
SHARED = (221.0, 383.0)
BELLS = (295.5, 314.5)


@pytest.fixture
def bells(cfg):
    cfg["fingerprint"]["tone_groups"] = [[66, 68], [128, 130], [220, 224], [382, 386]]
    cfg["fingerprint"]["interference"] = [
        {
            "name": "church bells",
            "marker_hz": [[294.5, 296.5], [313.5, 315.5], [436.5, 438.5]],
            "min_markers": 2,
            "prominence_db": 8,
            "ignore_hz": [[220, 224], [382, 386]],
        }
    ]
    return validate(cfg)


def spectrum(freqs, *tones, height=20.0):
    out = np.full(len(freqs), -90.0)
    for hz in tones:
        out[np.argmin(np.abs(freqs - hz))] += height
    return out


def meter(cfg):
    freqs = Analyzer(cfg).band_freqs
    baseline = Baseline("test", 0, freqs, spectrum(freqs), -80.0, -90.0)
    return freqs, baseline, ToneMeter(cfg, freqs, baseline)


def present(cfg, *tones, height=20.0):
    freqs, _, tone_meter = meter(cfg)
    return [t["low"] for t in tone_meter.measure(spectrum(freqs, *tones, height=height)) if t["present"]]


def test_shared_tones_do_not_count_while_the_bells_ring(bells):
    assert present(bells, *SHARED, *BELLS) == []


def test_shared_tones_count_without_the_bells(bells):
    assert present(bells, *SHARED) == [220, 382]


def test_mill_tones_still_count_through_the_bells(bells):
    assert present(bells, *MILL, *SHARED, *BELLS) == [66, 128]


def test_too_few_or_too_weak_markers_are_not_bells(bells):
    assert present(bells, *SHARED, BELLS[0]) == [220, 382]
    # Enough for a tone group (excess 8, prominence 6), short of the marker threshold
    bells["fingerprint"]["interference"][0]["prominence_db"] = 10
    assert present(bells, *SHARED, *BELLS, height=9.0) == [220, 382]


def test_ignored_tones_are_still_reported(bells):
    freqs, _, tone_meter = meter(bells)
    tone = tone_meter.measure(spectrum(freqs, *SHARED, *BELLS))[2]
    assert tone["present"] is False
    assert (tone["hz"], tone["db"], tone["excess"]) == (221.0, -70.0, 20.0)


def replay(cfg, minutes):
    """Score (tones, level) minutes after two days running. Returns the states."""
    freqs, baseline, _ = meter(cfg)
    processor = MinuteProcessor(cfg, freqs, baseline)
    running = [(MILL, -72.0)] * (2 * 1440)
    states = [
        processor.score(i * 60, spectrum(freqs, *tones), level, -95.0)["state"]
        for i, (tones, level) in enumerate(running + minutes)
    ]
    return states[len(running):]


def test_bells_during_a_stop_do_not_switch_it_on(bells):
    stop = [((), -76.0)] * 30
    ringing = [((*SHARED, *BELLS), -76.0)] * 20
    assert set(replay(bells, stop + ringing + stop)[30:]) == {OFF}
    without = copy.deepcopy(bells)
    without["fingerprint"]["interference"] = []
    assert ON in replay(without, stop + ringing + stop)[30:]


def test_bells_while_running_do_not_switch_it_off(bells):
    assert set(replay(bells, [((*MILL, *SHARED, *BELLS), -72.0)] * 40)) == {ON}


@pytest.mark.parametrize(
    "change",
    [
        {"name": ""},
        {"marker_hz": []},
        {"marker_hz": [[294.5, 296.5], [500, 502]]},
        {"marker_hz": [[294.5, 296.5], [313.6, 313.9]]},
        {"ignore_hz": []},
        {"ignore_hz": [[100, 110]]},
        {"min_markers": 0},
        {"min_markers": 4},
        {"min_markers": 1.5},
        {"prominence_db": 0},
    ],
)
def test_bad_settings_are_refused(bells, change):
    bells["fingerprint"]["interference"][0].update(change)
    with pytest.raises(ConfigError, match="interference"):
        validate(bells)
