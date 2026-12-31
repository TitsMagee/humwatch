import json

import numpy as np
import pytest

from conftest import sine
from humwatch import cli
from humwatch.config import ConfigError, validate
from humwatch.fingerprint import Baseline, load_baseline
from humwatch.mains import MainsFilter, MainsMeter, spells
from humwatch.minute import summarise
from humwatch.rescore import rescore
from humwatch.service import MinuteProcessor
from humwatch.spectrum import Analyzer
from humwatch.store import Store
from test_rescore import END, STOP_END, STOP_START, setup

NORMAL = 10 * np.log10(0.002**2)  # a sine of amplitude A reads 20 log10(A)


@pytest.fixture
def mains_cfg(cfg):
    cfg["mains"].update(enabled=True, normal_db=float(NORMAL))
    return validate(cfg)


def recorded(analyzer, *tones, seed=1, sound=0.002):
    """A minute of steady tones, as (hz, amplitude), over broadband noise."""
    rng = np.random.default_rng(seed)
    audio = sum((sine(hz, amplitude) for hz, amplitude in tones), np.zeros(96000))
    return summarise(60, [analyzer.process(60 + i, audio + rng.normal(0, sound, 96000)) for i in range(40)])


def processor_for(cfg, analyzer):
    freqs = analyzer.band_freqs
    return MinuteProcessor(cfg, freqs, Baseline("test", 0, freqs, np.full(len(freqs), -90.0), -60.0, -90.0))


def test_meter_reads_a_mains_tone_and_its_multiples(cfg):
    analyzer = Analyzer(cfg)
    meter = MainsMeter(50, analyzer.band_freqs)
    mains, _ = meter.measure_db(recorded(analyzer, (50, 0.01), (150, 0.01)).spectrum_db)
    assert mains == pytest.approx(-37.0, abs=0.2)


def test_meter_ignores_broadband_sound_and_other_tones(cfg):
    analyzer = Analyzer(cfg)
    meter = MainsMeter(50, analyzer.band_freqs)
    loud = recorded(analyzer, (50, 0.01), (67, 0.05), sound=0.02).spectrum_db
    mains, rest = meter.measure_db(loud)
    assert mains == pytest.approx(-40.0, abs=0.8)
    assert rest == pytest.approx(-26.0, abs=0.3)


def test_extra_hum_is_subtracted_and_the_sound_is_kept(mains_cfg):
    analyzer = Analyzer(mains_cfg)
    before = processor_for(mains_cfg, analyzer).process(recorded(analyzer, (67, 0.005), (50, 0.002)))
    after = processor_for(mains_cfg, analyzer).process(recorded(analyzer, (67, 0.005), (50, 0.02)))
    assert after["l90_measured"] - before["l90_measured"] > 10
    assert after["l90"] == pytest.approx(before["l90"], abs=0.4)
    assert after["mains_over"] == pytest.approx(20, abs=0.3) and before["mains_over"] == pytest.approx(0, abs=0.3)
    assert after["mains_cut"] == pytest.approx(after["l90_measured"] - after["l90"], abs=0.11)
    assert before["mains_cut"] < 0.2
    assert after["excess"] == pytest.approx(before["excess"], abs=0.4)
    assert json.dumps(after)


def test_a_level_is_never_raised_or_cut_below_normal_hum(mains_cfg):
    mains = MainsFilter(mains_cfg, Analyzer(mains_cfg).band_freqs)
    assert mains.correct(-50.0, 10 ** ((NORMAL - 20) / 10)) == pytest.approx(-50.0)
    # Hum that rose partway through: the median holds more of it than the L90 does
    assert mains.correct(-50.0, 10 ** (-30 / 10)) == pytest.approx(NORMAL)
    assert mains.correct(-68.0, 10 ** (-30 / 10)) == pytest.approx(-68.0)


def test_off_by_default_leaves_levels_alone(cfg):
    analyzer = Analyzer(cfg)
    row = processor_for(cfg, analyzer).process(recorded(analyzer, (50, 0.02)))
    assert row["l90"] == row["l90_measured"]
    assert row["mains_cut"] is None and row["mains_over"] is None


def test_config_needs_a_measured_normal(cfg):
    cfg["mains"]["enabled"] = True
    with pytest.raises(ConfigError, match="humwatch mains"):
        validate(cfg)
    cfg["mains"].update(normal_db=-40.0, hz=55)
    with pytest.raises(ConfigError, match="50 or 60"):
        validate(cfg)


def humming(cfg, tmp_path):
    """The rescore set-up, but with 12 dB more hum than normal from an hour into the stop."""
    freqs, baseline, store = setup(cfg, tmp_path)
    at50 = int(np.argmin(np.abs(freqs - 50)))
    with store.db:
        for t, blob in store.db.execute("SELECT t, centi_db FROM spectra").fetchall():
            spectrum = np.frombuffer(blob, dtype=np.int16).copy()
            spectrum[at50] = -8000 + 1200 * (t >= STOP_START)
            store.db.execute("UPDATE spectra SET centi_db=? WHERE t=?", (spectrum.tobytes(), t))
        store.db.execute("UPDATE minutes SET l90=-69.0 WHERE t>=?", (STOP_START,))
    cfg["mains"].update(enabled=True, normal_db=-82.2)
    return freqs, baseline, store


def test_a_stop_hidden_by_hum_is_found(cfg, tmp_path):
    freqs, baseline, store = humming(cfg, tmp_path)
    middle = STOP_START + 60 * 60
    cfg["mains"]["enabled"] = False
    blind = {row["t"]: row for row in rescore(cfg, store, freqs, baseline, STOP_START, END)[0]}
    assert blind[middle]["state"] == "on"
    cfg["mains"]["enabled"] = True
    rows = {row["t"]: row for row in rescore(cfg, store, freqs, baseline, STOP_START, END)[0]}
    assert rows[middle]["state"] == "off" and rows[END - 60]["state"] == "on"
    assert rows[middle]["l90"] < -69.0 and rows[middle]["mains_over"] == pytest.approx(12.4, abs=0.2)


def test_correcting_twice_gives_the_same_answer(cfg, tmp_path):
    freqs, baseline, store = humming(cfg, tmp_path)
    first, _ = rescore(cfg, store, freqs, baseline, STOP_START, END)
    store.restate(first)
    again, _ = rescore(cfg, store, freqs, baseline, STOP_START, END)
    assert first == again
    assert store.minutes_between("test", END - 60, END)[0][1] == -69.0  # the Pi keeps what was measured


def test_seeding_after_a_restart_matches_running_through(cfg, tmp_path):
    freqs, baseline, store = humming(cfg, tmp_path)
    rows, _ = rescore(cfg, store, freqs, baseline, 0, STOP_END)
    store.restate(rows)
    processor = MinuteProcessor(cfg, freqs, baseline)
    clean = processor.clean_levels(store.iter_spectra("test", len(freqs), 0, chunk=700))
    minutes = store.minutes_between("test", 0, STOP_END)
    assert set(clean) == set(range(0, END, 60))
    processor.seed([(row[0], row[1], row[3], row[4]) for row in minutes], clean)
    assert processor.detector.state == "off"
    unknown = MinuteProcessor(cfg, freqs, baseline)
    unknown.seed([(row[0], row[1], row[3], row[4]) for row in minutes])
    assert unknown.reference.value is None  # raw levels are never mixed in


def test_baseline_is_built_from_corrected_levels(cfg, tmp_path, monkeypatch):
    freqs, _, store = humming(cfg, tmp_path)
    (tmp_path / "stops.csv").write_text(f"{cli._clock(STOP_START)},{cli._clock(STOP_END)}\n")
    monkeypatch.setattr(cli, "load", lambda path: cfg)
    cli.main(["baseline", "--stops", str(tmp_path / "stops.csv")])
    assert load_baseline(cfg["paths"]["baseline"], "test").band_l90_db < -69.0


def test_spells_join_across_short_lulls_and_skip_blips():
    times = np.arange(0, 10 * 3600, 60)
    over = np.zeros(len(times))
    over[60:120] = 5.0
    over[150:180] = 4.0  # half an hour later: the same spell
    over[400:404] = 20.0  # a blip
    assert spells(times, over, 2.5) == [(3600, 10800, 5.0)]


def test_mains_command_reports_the_usual_strength(cfg, tmp_path, monkeypatch, capsys):
    freqs, _, store = humming(cfg, tmp_path)
    cfg["mains"].update(enabled=False, normal_db=None)
    monkeypatch.setattr(cli, "load", lambda path: cfg)
    monkeypatch.setattr(cli.time, "time", lambda: END)
    cli.main(["mains", "--days", "10"])
    out = capsys.readouterr().out
    assert '"normal_db": -82.2' in out
    assert f"{cli._clock(STOP_START)},{cli._clock(END)}" in out
