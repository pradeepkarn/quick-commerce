"""Build the Khilauna branding pack from the reference PNG.

Pixels are only cut out, recoloured as a whole (mono/white) and resized.
No shape is redrawn.
"""
import sys, os, json, shutil
sys.path.insert(0, sys.argv[3])
import numpy as np
from PIL import Image, ImageDraw
from scipy import ndimage as nd

SRC, OUT = sys.argv[1], sys.argv[2]
P = lambda *p: os.path.join(OUT, *p)
for d in ["source", "logo/full", "logo/smile", "logo/wordmark", "logo/tagline", "logo/symbol",
          "icons", "social", "proposals", "previews", "guide"]:
    os.makedirs(P(d), exist_ok=True)
if os.path.abspath(SRC) != os.path.abspath(P("source", "khilauna-reference-original.png")):
    shutil.copy(SRC, P("source", "khilauna-reference-original.png"))

img = Image.open(SRC).convert("RGBA")
arr = np.array(img)
alpha = arr[..., 3]

# ---- split into parts -------------------------------------------------
lab, n = nd.label(alpha > 40, structure=np.ones((3, 3)))
# grow labels into the faint anti-aliased edge so nothing is lost
dist, (iy, ix) = nd.distance_transform_edt(lab == 0, return_indices=True)
full_lab = lab[iy, ix]
full_lab[(alpha == 0)] = 0
full_lab[dist > 4] = 0

parts = {"burst": [], "wordmark": [], "smile": [], "tagline": [], "underline": []}
for i, sl in enumerate(nd.find_objects(lab), 1):
    if sl is None:
        continue
    m = lab == i
    if m.sum() < 30:
        continue
    rgb = arr[..., :3][m & (alpha > 200)]
    if len(rgb) == 0:
        rgb = arr[..., :3][m]
    r, g, b = np.median(rgb, 0)
    y0 = sl[0].start
    dark = r < 90 and g < 120
    if dark and y0 < 505:
        parts["wordmark"].append(i)
    elif dark:
        parts["tagline"].append(i)
    elif y0 >= 580 and r > 200 and g < 150:
        parts["underline"].append(i)
    elif y0 >= 500:
        parts["smile"].append(i)
    else:
        parts["burst"].append(i)
print({k: len(v) for k, v in parts.items()})

def mask_of(*names):
    ids = [i for nme in names for i in parts[nme]]
    return np.isin(full_lab, ids)

def layer(*names):
    a = arr.copy()
    a[..., 3] = np.where(mask_of(*names), arr[..., 3], 0)
    return Image.fromarray(a)

def trim(im, pad_frac=0.0):
    bb = im.getbbox()
    im = im.crop(bb)
    if pad_frac:
        p = int(round(max(im.size) * pad_frac))
        c = Image.new("RGBA", (im.width + 2 * p, im.height + 2 * p), (0, 0, 0, 0))
        c.paste(im, (p, p))
        im = c
    return im

def recolour(im, rgb):
    a = np.array(im)
    a[..., :3] = rgb
    return Image.fromarray(a)

def resize(im, w=None, h=None):
    if w is None:
        w = round(im.width * h / im.height)
    if h is None:
        h = round(im.height * w / im.width)
    return im.convert("RGBa").resize((w, h), Image.LANCZOS).convert("RGBA")

def save(im, path, webp=False):
    im.save(path, optimize=True)
    if webp:
        im.save(path.rsplit(".", 1)[0] + ".webp", quality=92, method=6)

# ---- measured colours --------------------------------------------------
def med(names):
    m = mask_of(*names) & (alpha > 250)
    return tuple(int(v) for v in np.median(arr[..., :3][m], 0))

colours = {}
for ci in parts["burst"]:
    m = (lab == ci) & (alpha > 250)
    c = tuple(int(v) for v in np.median(arr[..., :3][m], 0))
    cx = np.argwhere(lab == ci)[:, 1].mean()
    colours[cx] = c
burst_sorted = [colours[k] for k in sorted(colours)]  # left to right
measured = {
    "wordmark": med(["wordmark"]),
    "tagline": med(["tagline"]),
    "smile": med(["smile"]),
    "underline": med(["underline"]),
    "petal_coral": burst_sorted[0],
    "petal_yellow": burst_sorted[1],
    "petal_blue": burst_sorted[2],
    "petal_green": burst_sorted[3],
}
hexc = {k: "#%02X%02X%02X" % v for k, v in measured.items()}
print(hexc)
FOREST = measured["wordmark"]
WHITE = (255, 255, 255)

# ---- logo variants -------------------------------------------------------
PAD = 0.04
variants = {
    "full": ["burst", "wordmark", "smile", "tagline", "underline"],
    "wordmark": ["burst", "wordmark"],
    "tagline": ["tagline", "underline"],
    "symbol": ["burst"],
    "smile": ["burst", "wordmark", "smile"],   # main website logo: wordmark, petals and smile, no tagline
}
web_widths = {"full": [300, 600, 1200], "wordmark": [180, 360, 540], "tagline": [400, 800], "symbol": [128, 256, 512], "smile": [180, 360, 540]}
masters = {}
for key, names in variants.items():
    base = trim(layer(*names), PAD)
    masters[key] = base
    save(base, P("logo", key, f"khilauna-{key}-color.png"), webp=True)
    save(recolour(base, FOREST), P("logo", key, f"khilauna-{key}-mono-forest.png"))
    save(recolour(base, WHITE), P("logo", key, f"khilauna-{key}-white.png"))
    save(recolour(base, (0, 0, 0)), P("logo", key, f"khilauna-{key}-black.png"))
    for w in web_widths[key]:
        save(resize(base, w=w), P("logo", key, f"khilauna-{key}-color-{w}w.png"), webp=True)
        save(resize(recolour(base, WHITE), w=w), P("logo", key, f"khilauna-{key}-white-{w}w.png"))

# ---- icons (symbol on cream square) ---------------------------------------
CREAM = (255, 248, 236, 255)
sym = masters["symbol"].crop(masters["symbol"].getbbox())

# Favicons and app icons are made by icon.py (the logo's "k" with petals, and smile on app icons).
manifest = {
    "name": "Khilauna", "short_name": "Khilauna",
    "icons": [
        {"src": "/icon-192.png", "sizes": "192x192", "type": "image/png"},
        {"src": "/icon-512.png", "sizes": "512x512", "type": "image/png"},
        {"src": "/icon-512-maskable.png", "sizes": "512x512", "type": "image/png", "purpose": "maskable"},
    ],
    "theme_color": hexc["wordmark"], "background_color": "#FFFFFF", "display": "standalone",
}
json.dump(manifest, open(P("icons", "site.webmanifest"), "w"), indent=2)

# ---- social -----------------------------------------------------------------
def canvas(w, h, bg, logo, frac_w, frac_h=0.8):
    c = Image.new("RGBA", (w, h), bg)
    s = resize(logo, w=round(w * frac_w))
    if s.height > h * frac_h:
        s = resize(logo, h=round(h * frac_h))
    c.alpha_composite(s, ((w - s.width) // 2, (h - s.height) // 2))
    return c.convert("RGB")

full_tight = masters["full"].crop(masters["full"].getbbox())
canvas(1080, 1080, (255, 255, 255, 255), full_tight, 0.78).save(P("social", "avatar-full-logo-1080.png"), optimize=True)
canvas(1200, 630, (255, 255, 255, 255), full_tight, 0.72).save(P("social", "og-image-1200x630.png"), optimize=True)
canvas(1500, 500, CREAM, full_tight, 0.6).save(P("social", "x-header-1500x500.png"), optimize=True)

# ---- proposals (NOT approved: need the owner's yes) ---------------------
# (The smile logo, once a proposal here, is now approved: logo/smile.)
# reversed colour: letters + tagline white, burst/smile/underline keep colour
rc = arr.copy()
mw = mask_of("wordmark", "tagline")
rc[..., :3][mw] = 255
rc[..., 3] = np.where(mask_of(*variants["full"]), arr[..., 3], 0)
rev_colour = trim(Image.fromarray(rc), PAD)
save(rev_colour, P("proposals", "proposal-full-reversed-colour.png"))
on_green = Image.new("RGBA", rev_colour.size, FOREST + (255,))
on_green.alpha_composite(rev_colour)
on_green.convert("RGB").save(P("proposals", "proposal-full-reversed-colour-on-forest.png"), optimize=True)

json.dump({"measured_hex": hexc, "forest": "#%02X%02X%02X" % FOREST}, open(P("source", "measured-colours.json"), "w"), indent=2)
print("done")
