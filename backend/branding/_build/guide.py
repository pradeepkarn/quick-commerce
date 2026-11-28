import sys, os, json, shutil
sys.path.insert(0, sys.argv[2])
import pymupdf

B = sys.argv[1]
OUT = os.path.join(B, "guide", "Khilauna_Brand_Guide_v3.pdf")
meas = json.load(open(os.path.join(B, "source", "measured-colours.json")))["measured_hex"]

def lum(h):
    h = h.lstrip("#"); c = [int(h[i:i + 2], 16) / 255 for i in (0, 2, 4)]
    c = [v / 12.92 if v <= 0.03928 else ((v + 0.055) / 1.055) ** 2.4 for v in c]
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]

def ratio(a, b):
    la, lb = sorted([lum(a), lum(b)], reverse=True)
    return (la + 0.05) / (lb + 0.05)

palette = [
    ("Forest green", meas["wordmark"], "Wordmark letters. Main brand colour: text, buttons, links, prices."),
    ("Tagline teal", meas["tagline"], "Tagline letters only. Do not use elsewhere."),
    ("Sunshine yellow", meas["petal_yellow"], "Middle petal and the smile."),
    ("Coral", meas["petal_coral"], "Left petal and the tagline underline."),
    ("Sky blue", meas["petal_blue"], "Third petal."),
    ("Leaf green", meas["petal_green"], "Fourth petal."),
    ("Cream", "#FFF8EC", "Icon background and soft page panels."),
    ("White", "#FFFFFF", "Preferred background for the logo."),
]

CSS = """
* { font-family: sans-serif; }
body { color: #1d2b26; font-size: 10pt; line-height: 1.45; }
h1 { color: #014531; font-size: 26pt; margin: 0 0 4pt 0; }
h2 { color: #014531; font-size: 17pt; margin: 0 0 6pt 0; }
h3 { color: #014531; font-size: 11.5pt; margin: 10pt 0 3pt 0; }
.kicker { color: #FE6448; font-size: 8.5pt; font-weight: bold; margin-bottom: 2pt; }
.muted { color: #5b6b66; font-size: 9pt; }
.note { background-color: #FFF8EC; padding: 6pt; font-size: 9pt; }
.warn { background-color: #FFECE7; padding: 6pt; font-size: 9pt; }
table { border-collapse: collapse; width: 100%; font-size: 9pt; }
th { text-align: left; color: #014531; border-bottom: 1px solid #014531; padding: 3pt; }
td { border-bottom: 1px solid #dde4e1; padding: 3pt; vertical-align: top; }
code { font-family: monospace; font-size: 8.5pt; }
"""

def page(kicker, title, body):
    return f'<p class="kicker">{kicker}</p><h2>{title}</h2>{body}'

sections = []

sections.append(f"""
<p class="kicker">KHILAUNA / BRAND GUIDE</p>
<h1>Logo &amp; Brand Guide</h1>
<p class="muted">Edition 3 &middot; 7 November 2026 &middot; built from the approved reference logo</p>
<p>&nbsp;</p>
<img src="logo/full/khilauna-full-color-1200w.png" width="480"/>
<p>&nbsp;</p>
<p>This guide replaces Edition 2. Every logo file in this pack is cut straight from the approved reference
artwork. Nothing has been redrawn, retyped or re-shaped. Parts were separated by their exact pixels,
recoloured as a whole for the one-colour versions, and resized.</p>
<div class="note"><b>Rule for the website and everything else:</b> the logo never changes to fit a design.
The website theme, packaging and marketing change to fit the logo.</div>
""")

sections.append(page("01 / LOGO FAMILY", "Six approved parts", """
<p>Use the version made for the space you have. Never squeeze the full logo into a small space.</p>
<table>
<tr><th>Version</th><th>What it contains</th><th>Use it for</th></tr>
<tr><td><b>Full logo</b></td><td>Wordmark, burst, smile, tagline, underline</td><td><b>The website logo</b>: header, footer, sign-in pages, customer, seller and admin dashboards, emails. Also packaging, cartons, campaigns, social cover images</td></tr>
<tr><td><b>Smile logo</b></td><td>Wordmark, burst and smile, no tagline</td><td>Mid-size places where the tagline can't be read: small labels, stickers, merchandise</td></tr>
<tr><td><b>Wordmark</b></td><td>Wordmark letters and the four-petal burst</td><td>Seller portal, invoices, the smallest labels</td></tr>
<tr><td><b>Tagline</b></td><td>"Endless Ways to Smile." and its coral underline</td><td>Brand story panels and campaign graphics, always near the logo. Never as the main logo.</td></tr>
<tr><td><b>Symbol</b></td><td>The four petals only</td><td>Small stickers, patterns, decoration</td></tr>
<tr><td><b>App icon</b></td><td>The logo's own "k" under the four petals, on cream; the yellow smile is added at app-icon sizes</td><td>Browser tab (favicon), phone home screen, app stores, social profile pictures</td></tr>
</table>
<p>&nbsp;</p>
<img src="previews/01-logo-family.png" width="500"/>
<p class="muted">Each version comes in colour, one-colour forest green, white, and black.</p>
"""))

sections.append(page("02 / VERSIONS", "Full logo and wordmark", """
<h3>Full logo</h3>
<img src="logo/full/khilauna-full-color-1200w.png" width="380"/>
<p>The website logo, used in the header, footer, sign-in pages and emails. Preferred on white or cream.
The tagline is easy to read from about <b>280 px wide</b> on screen (the footer size) or <b>40 mm</b> in print.
In the header (about 155 px wide) the tagline is small and reads as part of the logo's shape.</p>
<h3>Smile logo and wordmark</h3>
<img src="logo/smile/khilauna-smile-color-540w.png" width="200"/> &nbsp; <img src="logo/wordmark/khilauna-wordmark-color-540w.png" width="200"/>
<p><b>Smile logo</b> (left): the full logo without the tagline, for places too small for the tagline.
<b>Wordmark</b> (right): letters and petals only, for the smallest spaces.</p>
"""))

sections.append(page("03 / VERSIONS", "Tagline and symbol", """
<h3>Tagline</h3>
<img src="logo/tagline/khilauna-tagline-color-800w.png" width="340"/>
<p>Always placed near a Khilauna logo. Never used alone as the main logo, and never paired with the
symbol alone.</p>
<h3>Symbol</h3>
<img src="logo/symbol/khilauna-symbol-color-512w.png" width="170"/>
<p>The four petals in fixed order, left to right: coral, yellow, blue, green. Use for stickers and decoration.
For icons use the app icon (section 8), which adds the "k" so it reads as Khilauna.</p>
"""))

sections.append(page("04 / ONE-COLOUR AND DARK BACKGROUNDS", "Mono, white and black", """
<p><b>Forest green (mono)</b>: stamps, rubber seals, one-ink print, invoices.<br/>
<b>White</b>: on forest green or other dark, plain backgrounds. Check that it is clearly readable first.<br/>
<b>Black</b>: newspaper, fax, thermal shipping-label printers.</p>
<img src="previews/04-header-sizes.png" width="500"/>
<p>Never put the colour logo straight on a dark background. The green letters disappear.
Never put any logo on a busy photo without a plain panel behind it.</p>
"""))

rows = "".join(
    f'<tr><td style="background-color:{h};border:1px solid #ccd;">&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;<br/>&nbsp;</td>'
    f'<td><b>{n}</b><br/><code>{h}</code></td><td>{ratio(h, "#FFFFFF"):.1f} : 1</td><td>{r}</td></tr>'
    for n, h, r in palette)
sections.append(page("05 / COLOUR", "Colours measured from the logo", f"""
<p>These values were measured from the logo's solid pixels (the middle of each shape, not the edges).
They replace the guessed values in Edition 2. A printer must still make CMYK values from a proof.</p>
<table>
<tr><th></th><th>Colour</th><th>Contrast on white</th><th>Where it is used</th></tr>
{rows}
</table>
<p>&nbsp;</p>
<div class="warn"><b>Readability rule.</b> Text needs a contrast of at least 4.5 : 1. Only forest green and tagline teal
pass on white. Yellow, coral, blue and leaf green are for decoration: shapes, badges, illustrations,
backgrounds behind dark text. Never use them for text, and never put white text on them.</div>
<p class="muted">The smile measures {meas['smile']} and the underline {meas['underline']}. These are within normal
variation of the yellow and coral petals, so treat them as the same colours.</p>
"""))

sections.append(page("06 / TYPE", "Logo lettering and website fonts", """
<h3>Logo lettering</h3>
<p>The letters in "khilauna" and in the tagline are part of the artwork. Never type them out in a font.
Always use the logo files.</p>
<h3>Fonts for the website, packaging and marketing</h3>
<table>
<tr><th>Role</th><th>Font</th><th>Weight</th></tr>
<tr><td>Headings</td><td>Nunito</td><td>700&ndash;800</td></tr>
<tr><td>Body text, forms, menus, seller tools</td><td>Inter</td><td>400&ndash;500</td></tr>
<tr><td>Buttons, prices, labels</td><td>Inter</td><td>600&ndash;700</td></tr>
<tr><td>Hindi / Devanagari (if added later)</td><td>Noto Sans Devanagari</td><td>400&ndash;700</td></tr>
</table>
<p>Use one rounded font for headings (Nunito), not both Nunito and Nunito Sans. Nunito and Inter are
free Google Fonts. Neither has Hindi letters, so use Noto Sans Devanagari for any Hindi text.</p>
"""))

sections.append(page("07 / SPACE AND SIZE", "Clear space and smallest sizes", """
<img src="previews/06-clear-space.png" width="440"/>
<p><b>X</b> = height of the lowercase "n" (marked in coral). Keep at least <b>half of X</b> empty on every
side of the logo. Use a full X on packaging and premium placements.</p>
<table>
<tr><th>Version</th><th>Smallest on screen</th><th>Smallest in print</th></tr>
<tr><td>Full logo</td><td>150 px wide (tagline readable from 280 px)</td><td>40 mm wide</td></tr>
<tr><td>Smile logo</td><td>100 px wide</td><td>25 mm wide</td></tr>
<tr><td>Wordmark</td><td>100 px wide</td><td>25 mm wide</td></tr>
<tr><td>Symbol</td><td>16 px (32 px preferred)</td><td>8 mm wide</td></tr>
</table>
<h3>Website sizes</h3>
<table>
<tr><th>Place</th><th>Version</th><th>Display width</th><th>File</th></tr>
<tr><td>Desktop header</td><td>Full logo</td><td>72 px tall (about 155 px wide)</td><td><code>public/brand/khilauna-full.webp</code></td></tr>
<tr><td>Mobile header, sign-in</td><td>Full logo</td><td>48 px tall</td><td><code>public/brand/khilauna-full.webp</code></td></tr>
<tr><td>Footer</td><td>Full logo</td><td>about 276 px wide</td><td><code>public/brand/khilauna-full.webp</code></td></tr>
<tr><td>Seller and admin sidebars</td><td>Full logo</td><td>48 px tall</td><td><code>public/brand/khilauna-full.webp</code></td></tr>
<tr><td>Email header</td><td>Full logo</td><td>60 px tall</td><td><code>public/brand/khilauna-full.png</code></td></tr>
<tr><td>Home hero</td><td>Full logo</td><td>360 px or more</td><td><code>khilauna-full-color-1200w</code></td></tr>
</table>
<p class="muted">Files are exported at 2&times; and 3&times; the display size so they stay sharp on phones.
WebP copies are smaller; PNG copies are for email and anything that does not support WebP.</p>
"""))

sections.append(page("08 / ICONS", "Favicon, app and social icons", """
<img src="previews/02-icons.png" width="480"/>
<img src="icons/app-icon-rounded-1024.png" width="120"/> &nbsp; <img src="icons/favicon-master-1024.png" width="120"/>
<p>The "k" and the petals are cut from the logo artwork itself, so the lettering is the brand's own, never a typed
font. They sit on a cream square in the same fan as the logo, with the logo's yellow smile under the "k".
<b>App icons</b> (left) leave room around the shapes; the <b>browser tab icon</b> (right) fills more of the
square so the "k" stays clear at 16 px. The tagline is never put in an icon; it lives in the full logo.</p>
<p>iPhone and Android-maskable files are full squares: the phone rounds the corners itself.</p>
<table>
<tr><th>File</th><th>Size</th><th>Use</th></tr>
<tr><td><code>favicon.ico</code></td><td>16, 32, 48</td><td>Browser tab (all browsers)</td></tr>
<tr><td><code>favicon-16/32/48.png</code></td><td>16&ndash;48 px</td><td>Browser tab</td></tr>
<tr><td><code>apple-touch-icon.png</code></td><td>180 px</td><td>iPhone home screen</td></tr>
<tr><td><code>icon-192.png</code>, <code>icon-512.png</code></td><td>192, 512 px</td><td>Android and installed web app</td></tr>
<tr><td><code>icon-512-maskable.png</code></td><td>512 px</td><td>Android round and squircle icons</td></tr>
<tr><td><code>app-icon-master-1024.png</code></td><td>1024 px</td><td>App stores; source for other sizes</td></tr>
<tr><td><code>site.webmanifest</code></td><td>&ndash;</td><td>Lists the app icons for browsers</td></tr>
<tr><td><code>social/avatar-icon-1080.png</code></td><td>1080 px</td><td>Instagram, Facebook, WhatsApp Business profile picture</td></tr>
<tr><td><code>social/avatar-full-logo-1080.png</code></td><td>1080 px</td><td>Where a profile picture is shown large and square</td></tr>
<tr><td><code>social/og-image-1200x630.png</code></td><td>1200&times;630</td><td>Link previews on WhatsApp, Facebook, X</td></tr>
</table>
<p class="muted">No favicon.svg is included. It needs a true vector logo, which does not exist yet (see section 10).</p>
"""))

sections.append(page("09 / DON'T", "What must never change", """
<ul>
<li>Do not stretch, squash, tilt or rotate the logo.</li>
<li>Do not retype "khilauna" or the tagline in any font.</li>
<li>Do not change the order or colours of the four petals.</li>
<li>Do not move, resize or recolour the smile or the underline on their own.</li>
<li>Do not add shadows, outlines, glows, gradients or 3D effects.</li>
<li>Do not use the colour logo on dark or busy backgrounds; use the white version on a plain panel.</li>
<li>Do not make new combinations (symbol + tagline, other slogans, seller co-branding) without approval. The app icon is the one approved combination of letter and symbol.</li>
<li>Do not use yellow, coral, blue or leaf green for text.</li>
<li>Do not use the logo below its smallest size (section 7).</li>
</ul>
"""))

sections.append(page("10 / STATUS", "Known limits of this pack", """
<div class="warn"><b>The logo is a picture, not a vector.</b> Every file here comes from one 1485 &times; 624 px
image. That is enough for the website, social media and small print. It is not enough for cartons, signs,
embroidery or anything large. A designer must trace the logo into a clean vector file (SVG, PDF, AI) that
matches this artwork exactly. Then every file in this pack should be exported again from that vector.</div>
<h3>Small flaws in the reference image</h3>
<ul>
<li>The left side of the "k" and the bottom of the smile are cut flat by 1&ndash;2 px at the image edge.</li>
<li>There is a slightly darker, blotchy patch at the bottom of the "k" and "h" letters.</li>
<li>Edges are a little soft and uneven when printed large.</li>
</ul>
<p>These are invisible at website sizes. The designer should correct them while making the vector, without
changing the design.</p>
<h3>Waiting for approval (in the <code>proposals</code> folder, not part of the approved family)</h3>
<img src="previews/03-proposals.png" width="380"/>
<ul>
<li><b>Reversed colour</b>: white letters with the coloured petals, smile and underline, for dark backgrounds. Keeps the logo colourful where the all-white version loses its colour.</li>
</ul>
"""))

sections.append(page("11 / FILES", "Folder map", """
<table>
<tr><th>Folder</th><th>Contents</th></tr>
<tr><td><code>logo/full</code></td><td>Full logo: colour, mono forest, white, black; web sizes 300/600/1200 px (PNG + WebP)</td></tr>
<tr><td><code>logo/smile</code></td><td>Smile logo: same colours; web sizes 180/360/540 px</td></tr>
<tr><td><code>logo/wordmark</code></td><td>Wordmark: same colours; web sizes 180/360/540 px</td></tr>
<tr><td><code>logo/tagline</code></td><td>Tagline: same colours; web sizes 400/800 px</td></tr>
<tr><td><code>logo/symbol</code></td><td>Symbol: same colours; web sizes 128/256/512 px</td></tr>
<tr><td><code>icons</code></td><td>Favicons, app icons, web app manifest</td></tr>
<tr><td><code>social</code></td><td>Profile pictures, link preview image, X/Twitter header</td></tr>
<tr><td><code>proposals</code></td><td>Ideas not yet approved</td></tr>
<tr><td><code>previews</code></td><td>Check sheets used in this guide</td></tr>
<tr><td><code>source</code></td><td>The untouched reference image and the measured colours</td></tr>
</table>
<p>Files without a width in the name are full-size masters (about 1500 px wide). Use the sized copies on the website.</p>
"""))

arch = pymupdf.Archive(B)
W, H = pymupdf.paper_size("a4")
MARGIN = 48
writer = pymupdf.DocumentWriter(OUT)
pageno = 0
for html in sections:
    story = pymupdf.Story(html=html, user_css=CSS, archive=arch)
    more = 1
    while more:
        dev = writer.begin_page(pymupdf.Rect(0, 0, W, H))
        more, _ = story.place(pymupdf.Rect(MARGIN, MARGIN, W - MARGIN, H - MARGIN - 20))
        story.draw(dev)
        writer.end_page()
        pageno += 1
writer.close()

# footer + page numbers
d = pymupdf.open(OUT)
for i, p in enumerate(d):
    if i == 0:
        continue
    p.insert_text((MARGIN, H - 28), "KHILAUNA  /  BRAND GUIDE  /  EDITION 3", fontsize=7, color=(0.36, 0.42, 0.4))
    p.insert_text((W - MARGIN - 12, H - 28), f"{i + 1:02d}", fontsize=7, color=(0.36, 0.42, 0.4))
try:
    d.rewrite_images(dpi_threshold=200, dpi_target=170, quality=88, lossy=True, lossless=True, bitonal=False, color=True, gray=True, set_to_gray=False)
except Exception as e:
    print("rewrite_images failed:", e)
tmp = OUT + ".tmp"
d.save(tmp, garbage=4, deflate=True)
d.close()
shutil.move(tmp, OUT)
print("pages done")
