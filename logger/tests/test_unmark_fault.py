import json

import pytest

from humwatch import cli
from humwatch.fingerprint import save_baseline
from humwatch.rescore import rescore
from test_mark_fault import iso, states, use_server
from test_pipeline import server  # noqa: F401  (fixture)
from test_rescore import END, STOP_END, STOP_START, setup

DEAD = STOP_START + 600


def marked(cfg, tmp_path, monkeypatch):
    """A marked stop, with one minute in it that the logger caught itself."""
    freqs, baseline, store = setup(cfg, tmp_path)
    save_baseline(cfg["paths"]["baseline"], baseline)
    with store.db:
        store.db.execute("UPDATE minutes SET state='fault', groups_present=NULL, l90=-120 WHERE t=?", (DEAD,))
    store.mark_fault("test", STOP_START, STOP_END)
    monkeypatch.setattr(cli, "load", lambda path: cfg)
    return freqs, baseline, store


def run(*extra):
    cli.main(["unmark-fault", "--from", iso(STOP_START), "--until", iso(STOP_END), *extra])


def replying(httpd, body):
    """Make the test server answer with a body."""
    handler = httpd.RequestHandlerClass

    class Replying(handler):
        def end_headers(self):
            super().end_headers()
            self.wfile.write(body)

    httpd.RequestHandlerClass = Replying


READABLE = [t for t in range(STOP_START, STOP_END, 60) if t != DEAD]


def test_undoes_what_the_server_says_was_marked(cfg, tmp_path, monkeypatch, server):  # noqa: F811
    freqs, baseline, store = marked(cfg, tmp_path, monkeypatch)
    use_server(cfg, server)
    replying(server, json.dumps({"times": READABLE}).encode())
    run()
    path, _, body = server.seen[0]
    assert path == "/api/unmark-fault.php" and json.loads(body)["dry_run"] is False
    after = states(store)
    assert {t for t, state in after.items() if state == "fault"} == {DEAD}
    assert after[STOP_START] == "unknown"
    rows, _ = rescore(cfg, store, freqs, baseline, STOP_START, END)
    scored = {row["t"]: row["state"] for row in rows}
    assert scored[STOP_START + 60 * 60] == "off" and DEAD not in scored


def test_dry_run_changes_nothing(cfg, tmp_path, monkeypatch, server, capsys):  # noqa: F811
    _, _, store = marked(cfg, tmp_path, monkeypatch)
    use_server(cfg, server)
    replying(server, json.dumps({"times": READABLE}).encode())
    before = states(store)
    run("--dry-run")
    assert json.loads(server.seen[0][2])["dry_run"] is True
    assert states(store) == before
    assert f"to undo       {len(READABLE)}" in capsys.readouterr().out


@pytest.mark.parametrize("status,body,message", [(404, b"", "unmark-fault.php"), (200, b"", "made no sense")])
def test_a_refusal_leaves_the_pi_alone(cfg, tmp_path, monkeypatch, server, status, body, message):  # noqa: F811
    _, _, store = marked(cfg, tmp_path, monkeypatch)
    use_server(cfg, server)
    server.status = status
    replying(server, body)
    before = states(store)
    with pytest.raises(SystemExit, match=message):
        run()
    assert states(store) == before


def test_without_a_server_a_dead_level_stays_a_fault(cfg, tmp_path, monkeypatch):
    _, _, store = marked(cfg, tmp_path, monkeypatch)
    run("--local-only")
    assert {t for t, state in states(store).items() if state == "fault"} == {DEAD}
