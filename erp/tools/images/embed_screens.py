"""
@file embed_screens.py
@path erp/tools/images/embed_screens.py
@project JS web-platform
@author JS
@created 2026
@description Embeds the screenshots into the hero mockup SVGs of the home page as base64 data
             URIs (an SVG in <img> must not load external files). The images are resized and
             converted to WebP first to keep the size down. A tool of the developer - it lives
             outside src/assets, so the build never publishes it.
@usage pip install pillow   &&   python3 erp/tools/images/embed_screens.py [folder]
       (folder of the SVGs and screenshots, default erp/src/assets/images/home)
@dependencies Pillow; hero-mockup-*.svg and the dashboard_sc_*.png screenshots of the folder.
"""
import base64, io, re, sys
from pathlib import Path
from PIL import Image

HERE = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2] / "src/assets/images/home"
SVGS = ["hero-mockup-cs.svg", "hero-mockup-en.svg"]
# file -> max width in px (2x the screen size in the SVG for retina displays)
SCREENS = {"dashboard_sc_desktop.png": 1160, "dashboard_sc_mobil.png": 344}

def to_data_uri(name: str, max_w: int) -> str:
    img = Image.open(HERE / name).convert("RGB")
    if img.width > max_w:
        img = img.resize((max_w, round(img.height * max_w / img.width)), Image.LANCZOS)
    buf = io.BytesIO()
    img.save(buf, "WEBP", quality=80, method=6)
    return "data:image/webp;base64," + base64.b64encode(buf.getvalue()).decode()

uris = {n: to_data_uri(n, w) for n, w in SCREENS.items()}
for svg_name in SVGS:
    p = HERE / svg_name
    if not p.exists():
        continue
    svg = p.read_text(encoding="utf-8")
    for n, uri in uris.items():
        svg = re.sub(r'href="[^"]*' + re.escape(n) + '"', f'href="{uri}"', svg)
    out = p.with_name(p.stem + "-embedded.svg")
    out.write_text(svg, encoding="utf-8")
    print(f"{out.name}: {out.stat().st_size / 1024:.0f} kB")