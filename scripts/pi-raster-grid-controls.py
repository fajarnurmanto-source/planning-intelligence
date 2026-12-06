"""Exercise the existing grid adapter with authored geometry, never document values."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import cv2
import numpy as np

adapter = Path(__file__).with_name("pi-raster-grid.py").resolve()

with tempfile.TemporaryDirectory(prefix="pi-grid-controls-") as name:
    root = Path(name).resolve()
    assert root.parent == Path(tempfile.gettempdir()).resolve()

    def run(image, label, wrong_pin=False):
        source = root / (label + ".png")
        assert cv2.imwrite(str(source), image)
        pin = hashlib.sha256(source.read_bytes()).hexdigest().upper()
        result = json.loads(subprocess.check_output([
            sys.executable, str(adapter), str(source), "0" * 64 if wrong_pin else pin,
            str(root / (label + "-clean.png"))
        ], timeout=45, text=True))
        assert hashlib.sha256(source.read_bytes()).hexdigest().upper() == pin
        return result

    def table(image, xs, ys):
        for x in xs:
            cv2.line(image, (x, ys[0]), (x, ys[-1]), 0, 3)
        for y in ys:
            cv2.line(image, (xs[0], y), (xs[-1], y), 0, 3)

    regular = np.full((900, 900), 255, dtype=np.uint8)
    table(regular, [60, 260, 460, 660], [60, 260, 460, 660])
    r = run(regular, "regular")
    assert r["state"] == "CLOSED_RECTANGULAR_GRID_CANDIDATE"
    assert r["coverage"] == "FULL_CONNECTED_COMPONENT"
    assert len(r["cell_rectangles"]) == 9, {k:r[k] for k in ("x_edges", "y_edges", "cell_rectangles")}

    decorated = regular.copy()
    cv2.rectangle(decorated, (659, 660), (899, 899), 0, -1)
    r = run(decorated, "decoration")
    assert r["state"] == "CLOSED_RECTANGULAR_GRID_CANDIDATE", r
    assert r["coverage"] == "OBSERVED_CLOSED_SUBFRAME_ONLY_REMAINDER_HELD"
    # The decoration obscures the bottom rule; only the two fully closed
    # rows above it qualify. Never recover the third row by extrapolation.
    assert len(r["cell_rectangles"]) == 6, {k:r[k] for k in ("x_edges", "y_edges", "cell_rectangles")}
    assert max(r["x_edges"]) <= 662 and max(r["y_edges"]) <= 462

    two = np.full((900, 1600), 255, dtype=np.uint8)
    table(two, [60, 260, 460, 660], [60, 260, 460, 660])
    table(two, [860, 1060, 1260, 1460], [60, 260, 460, 660])
    assert run(two, "ambiguous")["state"] == "GRID_UNIQUE_CLOSED_FRAME_HOLD"
    assert run(regular, "pin", True)["state"] == "GRID_RASTER_PIN_HOLD"

print(json.dumps({"state": "PASS", "controls": 4, "source_mutation": False,
                  "scope": "AUTHORED_GEOMETRY_ONLY_NOT_REAL_DOCUMENT_ACCEPTANCE"}))
