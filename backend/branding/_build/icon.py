"""Khilauna app icon and favicon: the logo's own "k", four-petal burst and smile on a cream square.
Shapes are cut from the reference logo by their pixels and only scaled/moved; nothing is redrawn or retyped."""
import sys, os
sys.path.insert(0, sys.argv[3])
import numpy as np
from PIL import Image, ImageDraw
from scipy import ndimage as nd

SRC, OUT = sys.argv[1], sys.argv[2]
os.makedirs(OUT, exist_ok=True)
arr = np.array(Image.open(SRC).convert("RGBA"))
alpha = arr[..., 3]
lab, n = nd.label(alpha > 40, structure=np.ones((3, 3)))
dist, (iy, ix) = nd.distance_transform_edt(lab == 0, return_indices=True)
full = lab[iy, ix]; full[(alpha == 0) | (dist > 4)] = 0

def comp_at(y, x):
    return lab[y, x]

objs = nd.find_objects(lab)
def pick(pred):
    ids = []
    for i, sl in enumerate(objs, 1):
        if sl is None or (lab[sl] == i).sum() < 30: continue
        if pred(sl, i): ids.append(i)
    return ids

def med(i):
    m = (lab == i) & (alpha > 200)
    return np.median(arr[..., :3][m], 0)

k_ids = pick(lambda sl, i: sl[1].start < 5 and sl[0].start < 505 and med(i)[0] < 90)            # the "k" touches x=0
burst_ids = pick(lambda sl, i: sl[0].start < 240 and not (med(i)[0] < 90 and med(i)[1] < 120))   # coloured petals
smile_ids = pick(lambda sl, i: sl[0].start >= 500 and sl[1].start < 600 and med(i)[0] > 200)
assert len(k_ids) == 1 and len(burst_ids) == 4 and len(smile_ids) == 1, (k_ids, burst_ids, smile_ids)

def layer(ids):
    a = arr.copy(); a[..., 3] = np.where(np.isin(full, ids), alpha, 0)
    im = Image.fromarray(a); return im.crop(im.getbbox()), im.getbbox()

k, kbox = layer(k_ids)
burst, bbox = layer(burst_ids)
smile, sbox = layer(smile_ids)

def scale(im, f):
    return im.convert("RGBa").resize((max(1, round(im.width * f)), max(1, round(im.height * f))), Image.LANCZOS).convert("RGBA")

CREAM = (255, 248, 236, 255)

def compose(S, with_smile=False, bleed=False, safe=1.0, zoom=1.0):
    """S: canvas size. bleed: full square (iOS/maskable). safe: shrink content into the middle `safe` fraction.
    zoom: enlarge the content (tiny favicons need less padding)."""
    safe = safe * zoom
    c = Image.new("RGBA", (S, S), (0, 0, 0, 0))
    d = ImageDraw.Draw(c)
    if bleed:
        d.rectangle([0, 0, S, S], fill=CREAM)
    else:
        d.rounded_rectangle([0, 0, S - 1, S - 1], radius=round(S * 0.22), fill=CREAM)
    # Group: k (height h) with the burst above-right and, optionally, the smile below.
    kh = (0.40 if not with_smile else 0.34) * S * safe
    f = kh / k.height
    ks = scale(k, f)
    fb = (0.60 if not with_smile else 0.54) * S * safe / burst.width
    bs = scale(burst, fb)
    # Place relative positions in a group box, then centre the group.
    kx, ky = 0, bs.height * 0.80          # k starts under the lower part of the burst
    bx = ks.width * 0.5 - bs.width * 0.40   # burst's fan centred a little right of the k's middle
    items = [(bs, bx, 0), (ks, kx, ky)]
    if with_smile:
        ss = scale(smile, f * 0.80)
        items.append((ss, ks.width / 2 - ss.width / 2, ky + ks.height + 0.035 * S))
    minx = min(x for _, x, _ in items); maxx = max(x + im.width for im, x, _ in items)
    miny = min(y for _, _, y in items); maxy = max(y + im.height for im, _, y in items)
    ox = (S - (maxx - minx)) / 2 - minx; oy = (S - (maxy - miny)) / 2 - miny
    for im, x, y in items:
        c.alpha_composite(im, (round(x + ox), round(y + oy)))
    return c

def small(S, **kw):
    """Draw big, then scale down, for crisp small sizes."""
    big = compose(S * 8, **kw)
    return big.convert("RGBa").resize((S, S), Image.LANCZOS).convert("RGBA")

def export_all(out):
    os.makedirs(out, exist_ok=True)
    tab = dict(with_smile=True, zoom=1.2)       # browser tab: k + petals + smile, tight padding (owner, 2026-11-07)
    for s in (16, 32, 48):
        small(s, **tab).save(os.path.join(out, f"favicon-{s}.png"), optimize=True)
    small(64, **tab).save(os.path.join(out, "favicon.ico"), sizes=[(16, 16), (32, 32), (48, 48)])
    app = dict(with_smile=True)                 # app icons: k + petals + smile
    small(180, bleed=True, **app).convert("RGB").save(os.path.join(out, "apple-touch-icon.png"), optimize=True)
    small(192, **app).save(os.path.join(out, "icon-192.png"), optimize=True)
    compose(512, **app).save(os.path.join(out, "icon-512.png"), optimize=True)
    compose(512, bleed=True, safe=0.78, **app).save(os.path.join(out, "icon-512-maskable.png"), optimize=True)
    compose(1024, bleed=True, **app).convert("RGB").save(os.path.join(out, "app-icon-master-1024.png"), optimize=True)
    compose(1024, **app).save(os.path.join(out, "app-icon-rounded-1024.png"), optimize=True)
    compose(1080, bleed=True, safe=0.85, **app).convert("RGB").save(os.path.join(out, "avatar-1080.png"), optimize=True)
    compose(1024, **tab).save(os.path.join(out, "favicon-master-1024.png"), optimize=True)

if __name__ == "__main__":
    export_all(OUT)
    print("ok")
