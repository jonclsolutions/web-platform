"""
@file build_services_devices.py
@path erp/tools/images/build_services_devices.py
@project JS web-platform
@author JS
@created 2026
@description Builds the devices picture of the Services page (variant C, 2026-12): the same app in
             three sizes - phone, tablet (portrait) and desktop monitor - side by side on one
             baseline, joined at the top by a dashed lime line with dots, a soft lime floor under
             them. The screens are real screenshots of the dark administration as a skeleton (small
             text replaced by rounded bars), embedded as base64 WebP (an SVG loaded via <img> must
             not reference external files), each at 2x its screen area. The labels (Mobile / Tablet
             / Desktop) are NOT in the picture - the page shows them as translated text under it.
             A tool of the developer - it lives outside src/assets, so the build never publishes it.
@usage       pip install pillow
             python3 erp/tools/images/build_services_devices.py [folder]
             (folder of the screenshots and of the output, default erp/src/assets/images/services)
             Output: services-main.svg (1600 x 700, the default of the media slot services.main).
@dependencies Pillow; screen-phone-portal.webp, screen-tablet-shop.webp, screen-monitor-dashboard.webp.
"""
import base64
import io
import sys
from pathlib import Path

from PIL import Image

HERE = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[2] / "src/assets/images/services"
SCALE = 2
WEBP_QUALITY = 84

FRAME = "#151517"          # device body
EDGE = "#56682a"           # device edge (dark lime)
LIME = "#c6f24e"

# device -> (screenshot, frame x, y, w, h, frame radius, screen x, y, w, h, screen radius)
DEVICES = {
    "phone": ("screen-phone-portal.webp", 170, 210, 180, 371, 34, 180, 220, 160, 351, 24),
    "tablet": ("screen-tablet-shop.webp", 430, 110, 380, 520, 28, 446, 126, 348, 488, 12),
    "monitor": ("screen-monitor-dashboard.webp", 860, 90, 600, 372, 18, 874, 104, 572, 328, 6),
}


def data_uri(name: str, w: int, h: int) -> str:
    """The screenshot scaled to cover w x h at 2x (only down), as a WebP data URI."""
    img = Image.open(HERE / name).convert("RGB")
    scale = max(w * SCALE / img.width, h * SCALE / img.height)
    if scale < 1:
        img = img.resize((round(img.width * scale), round(img.height * scale)), Image.LANCZOS)
    buf = io.BytesIO()
    img.save(buf, "WEBP", quality=WEBP_QUALITY, method=6)
    return "data:image/webp;base64," + base64.b64encode(buf.getvalue()).decode()


def device(key: str) -> str:
    shot, fx, fy, fw, fh, fr, sx, sy, sw, sh, sr = DEVICES[key]
    uri = data_uri(shot, sw, sh)
    out = [
        f'<rect x="{fx + 1}" y="{fy + 1}" width="{fw - 2}" height="{fh - 2}" rx="{fr}" fill="{FRAME}" stroke="{EDGE}" stroke-width="2"/>',
        f'<clipPath id="s-{key}"><rect x="{sx}" y="{sy}" width="{sw}" height="{sh}" rx="{sr}"/></clipPath>',
        f'<image href="{uri}" x="{sx}" y="{sy}" width="{sw}" height="{sh}" preserveAspectRatio="xMidYMin slice" clip-path="url(#s-{key})"/>',
    ]
    if key == "phone":   # front camera over the screen
        out.append(f'<circle cx="{fx + fw / 2}" cy="{fy + 22}" r="6" fill="#000"/>')
    if key == "monitor":  # power light
        out.append(f'<circle cx="{fx + fw / 2}" cy="{fy + fh - 13.5}" r="3.5" fill="#8aa83a"/>')
    return "".join(out)


def build() -> str:
    parts = [
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 700" width="1600" height="700" role="img">',
        '<defs><radialGradient id="floor"><stop offset="0" stop-color="#c6f24e" stop-opacity=".22"/>'
        '<stop offset="1" stop-color="#c6f24e" stop-opacity="0"/></radialGradient>'
        '<linearGradient id="stand" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#1b1b1e"/>'
        '<stop offset="1" stop-color="#101012"/></linearGradient></defs>',
        '<ellipse cx="800" cy="635" rx="675" ry="35" fill="url(#floor)"/>',
        # dashed line joining the three devices (the motif of the service map)
        f'<g fill="none" stroke="{LIME}" stroke-opacity=".35" stroke-width="1.5" stroke-dasharray="5 6">'
        '<path d="M260 205V70H1160V85"/><path d="M620 70V105"/></g>',
        f'<g fill="{LIME}" fill-opacity=".6"><circle cx="260" cy="70" r="3.5"/><circle cx="620" cy="70" r="3.5"/><circle cx="1160" cy="70" r="3.5"/></g>',
        # monitor stand and base (behind the monitor)
        '<path d="M1115.2 458H1204.8L1230 554H1090Z" fill="url(#stand)"/>',
        '<rect x="1010" y="552" width="300" height="12" rx="6" fill="#121214"/>',
        device("phone"), device("tablet"), device("monitor"),
        "</svg>",
    ]
    return "".join(parts)


if __name__ == "__main__":
    out = HERE / "services-main.svg"
    out.write_text(build(), encoding="utf-8")
    print(f"-> {out.name} ({out.stat().st_size / 1024:.0f} kB)")
