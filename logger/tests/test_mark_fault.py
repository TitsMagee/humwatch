import json
from datetime import datetime

import numpy as np
import pytest

from humwatch import cli
from humwatch.rescore import rescore
from humwatch.service import MinuteProcessor
from humwatch.store import Store
from test_pipeline import server  # noqa: F401  (fixture)
from test_rescore import END, STOP_END, STOP_START, setup


def iso(t):
    return datetime.fromtimestamp(t).isoformat()


def run(monkeypatch, cfg, *extra):
    monkeypatch.setattr(cli, "load", lambda path: cfg)
    cli.main(["mark-fault", "--from", iso(STOP_START), "--until", iso(STOP_END), *extra])


def states(store):
    return {row[0]: row[4] for row in store.minutes_between("test", 0, END)}


def sent_everything(store):
    store.ack(10**9)


def use_server(cfg, httpd):
    cfg["upload"].update(url=f"http://127.0.0.1:{httpd.server_port}", secret="s" * 40)


def test_marks_only_the_range(cfg, tmp_path, monkeypatch, server):  # noqa: F811
    _, _, store = setup(cfg, tmp_path)
    sent_everything(store)
    use_server(cfg, server)
    run(monkeypatch, cfg)
    path, _, body = server.seen[0]
    assert path == "/api/mark-fault.php"
    assert json.loads(body) == {"mic_period": "test", "from": STOP_START, "until": STOP_END}
    after = states(store)
    assert {t for t, state in after.items() if state == "fault"} == set(range(STOP_START, STOP_END, 60))
    assert store.minutes_between("test", STOP_START, STOP_START + 60)[0][1] == -80.0  # level kept
    run(monkeypatch, cfg)  # repeating is harmless
    assert states(store) == after


def test_dry_run_changes_nothing(cfg, tmp_path, monkeypatch, server, capsys):  # noqa: F811
    _, _, store = setup(cfg, tmp_path)
    sent_everything(store)
    use_server(cfg, server)
    before = states(store)
    run(monkeypatch, cfg, "--dry-run")
    assert states(store) == before and server.seen == []
    assert "90" in capsys.readouterr().out


def test_server_failure_leaves_the_pi_alone(cfg, tmp_path, monkeypatch, server):  # noqa: F811
    _, _, store = setup(cfg, tmp_path)
    sent_everything(store)
    use_server(cfg, server)
    server.status = 404
    before = states(store)
    with pytest.raises(SystemExit, match="mark-fault.php"):
        run(monkeypatch, cfg)
    assert states(store) == before


def test_waits_for_queued_minutes(cfg, tmp_path, monkeypatch, server):  # noqa: F811
    """A minute still queued would reach the server later and overwrite the fault."""
    _, _, store = setup(cfg, tmp_path)
    use_server(cfg, server)
    with pytest.raises(SystemExit, match="waiting to be sent"):
        run(monkeypatch, cfg)
    assert server.seen == [] and "fault" not in states(store).values()


@pytest.mark.parametrize("start,end", [(STOP_END, STOP_START), (STOP_START, 2**33), (END + 3600, END + 7200)])
def test_refuses_a_bad_range(cfg, tmp_path, monkeypatch, start, end):
    _, _, store = setup(cfg, tmp_path)
    monkeypatch.setattr(cli, "load", lambda path: cfg)
    with pytest.raises(SystemExit):
        cli.main(["mark-fault", "--from", iso(start), "--until", iso(end), "--local-only"])
    assert "fault" not in states(store).values()


def test_marked_minutes_are_not_learned_from_or_rescored(cfg, tmp_path):
    freqs, baseline, store = setup(cfg, tmp_path)
    assert store.mark_fault("test", STOP_START, STOP_END) == 90
    times, spectra = store.spectra("test")
    assert len(times) == len(spectra) == END // 60 - 90
    assert not ((times >= STOP_START) & (times < STOP_END)).any()
    rows, _ = rescore(cfg, store, freqs, baseline, STOP_START - 3600, END)
    assert not any(STOP_START <= row["t"] < STOP_END for row in rows)
    assert all(row["state"] != "off" for row in rows)


def test_fault_levels_stay_out_of_the_usual_level_after_a_restart(cfg, tmp_path):
    freqs, baseline, _ = setup(cfg, tmp_path)
    processor = MinuteProcessor(cfg, freqs, baseline)
    hours = 30
    processor.seed([(h * 3600, -72.0, 3, "on") for h in range(hours)])
    processor.seed([(h * 3600, -20.0, None, "fault") for h in range(hours, hours + 60)])
    processor.seed([((hours + 60) * 3600, -72.0, 3, "on")])
    assert processor.reference.value == -72.0
    assert np.isfinite(processor.reference.value)
