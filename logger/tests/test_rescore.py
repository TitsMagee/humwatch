import json

import numpy as np
import pytest

from humwatch.fingerprint import Baseline
from humwatch.rescore import rescore
from humwatch.spectrum import Analyzer
from humwatch.store import Store
from humwatch.uploader import Uploader
from test_pipeline import server  # noqa: F401  (fixture)

DAY = 86400
STOP_START = 2 * DAY
STOP_END = STOP_START + 90 * 60
END = STOP_END + 60 * 60


def setup(cfg, tmp_path):
    """Two days running, a 90 minute stop, an hour running: all stored as 'on', as an old fingerprint saw it."""
    freqs = Analyzer(cfg).band_freqs
    quiet = np.full(len(freqs), -90.0)
    running = quiet.copy()
    for hz in (67.0, 129.0):
        running[np.argmin(np.abs(freqs - hz))] = -60.0
    baseline = Baseline("test", 0, freqs, quiet, -80.0, -90.0)
    store = Store(tmp_path)
    for t in range(0, END, 60):
        stopped = STOP_START <= t < STOP_END
        level = -80.0 if stopped else -72.0
        store.save_minute(
            {"t": t, "mic_period": "test", "l90": level, "sub_l50": -95.0, "groups_present": 3, "state": "on"},
            quiet if stopped else running,
        )
    return freqs, baseline, store


def test_rescore_finds_a_stop_the_old_states_missed(cfg, tmp_path):
    freqs, baseline, store = setup(cfg, tmp_path)
    rows, changes = rescore(cfg, store, freqs, baseline, STOP_START - 3600, END)
    assert rows[0]["t"] == STOP_START - 3600 and rows[-1]["t"] == END - 60
    states = {row["t"]: row["state"] for row in rows}
    assert states[STOP_START + 60 * 60] == "off"
    assert states[STOP_START - 60] == "on" and states[END - 60] == "on"
    assert changes[("on", "off")] > 60 and changes[("on", "on")] > 0
    stopped = next(row for row in rows if row["t"] == STOP_START + 60 * 60)
    assert stopped["groups_present"] == 0 and stopped["provisional"] is True
    assert stopped["excess"] == 0.0 and stopped["wind"] is False
    assert json.dumps(rows)  # must be plain JSON for the upload


def test_restate_changes_only_the_pi_states(cfg, tmp_path):
    freqs, baseline, store = setup(cfg, tmp_path)
    queued = len(store.next_batch(10**6))
    rows, _ = rescore(cfg, store, freqs, baseline, STOP_START, END)
    store.restate(rows)
    stored = {t: (state, groups) for t, _, _, groups, state in store.minutes_between("test", 0, END)}
    assert stored[STOP_START + 60 * 60] == ("off", 0)
    assert stored[STOP_START - 60] == ("on", 3)  # before since: untouched
    assert len(store.next_batch(10**6)) == queued  # nothing new queued for the live upload


def test_faults_stay_and_pruned_minutes_are_only_replayed(cfg, tmp_path):
    freqs, baseline, store = setup(cfg, tmp_path)
    fault_t = STOP_START + 30 * 60
    with store.db:
        store.db.execute("UPDATE minutes SET state='fault', groups_present=NULL WHERE t=?", (fault_t,))
        store.db.execute("DELETE FROM spectra WHERE t<?", (DAY,))
    rows, _ = rescore(cfg, store, freqs, baseline, DAY // 2, END)
    times = {row["t"] for row in rows}
    assert fault_t not in times
    assert min(times) == DAY  # minutes with no spectrum left are not changed
    assert {row["t"]: row["state"] for row in rows}[STOP_START + 60 * 60] == "off"


def test_rescore_refuses_spectra_from_another_band(cfg, tmp_path):
    freqs, baseline, store = setup(cfg, tmp_path)
    with pytest.raises(ValueError, match="different band"):
        rescore(cfg, store, freqs[:-1], baseline, STOP_START, END)


def test_send_rescored_batches_and_reports_a_missing_endpoint(cfg, server):  # noqa: F811
    cfg["upload"].update(url=f"http://127.0.0.1:{server.server_port}", secret="s" * 40)
    uploader = Uploader(cfg)
    uploader.batch = 2
    assert uploader.send_rescored([{"t": t} for t in range(5)]) == 5
    assert {path for path, _, _ in server.seen} == {"/api/rescore.php"}
    assert [len(json.loads(body)["minutes"]) for _, _, body in server.seen] == [2, 2, 1]
    server.status = 404
    with pytest.raises(RuntimeError, match="rescore.php"):
        uploader.send_rescored([{"t": 1}])
