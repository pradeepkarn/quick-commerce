import sys, os; sys.path.insert(0, sys.argv[2])
from PIL import Image, ImageDraw
B = sys.argv[1]; L = lambda *p: Image.open(os.path.join(B, *p)).convert("RGBA")
FOREST=(1,69,49,255); CREAM=(255,248,236,255)
def fit(im, w, h):
    r=min(w/im.width, h/im.height); return im.convert("RGBa").resize((max(1,int(im.width*r)),max(1,int(im.height*r))),Image.LANCZOS).convert("RGBA")
def checker(w,h):
    c=Image.new("RGBA",(w,h),(255,255,255,255)); d=ImageDraw.Draw(c)
    for y in range(0,h,16):
        for x in range(0,w,16):
            if (x//16+y//16)%2: d.rectangle([x,y,x+15,y+15],fill=(225,225,225,255))
    return c
def sheet(rows, cell=(420,200), out="x.png"):
    cols=max(len(r[1]) for r in rows); W=cols*(cell[0]+20)+20; H=len(rows)*(cell[1]+50)+20
    s=Image.new("RGBA",(W,H),(245,245,245,255)); d=ImageDraw.Draw(s)
    for ri,(title,items) in enumerate(rows):
        y=20+ri*(cell[1]+50); d.text((20,y),title,fill=(40,40,40,255))
        for ci,(im,bg) in enumerate(items):
            x=20+ci*(cell[0]+20)
            tile=checker(*cell) if bg=="checker" else Image.new("RGBA",cell,bg)
            f=fit(im,cell[0]-40,cell[1]-40); tile.alpha_composite(f,((cell[0]-f.width)//2,(cell[1]-f.height)//2))
            s.paste(tile,(x,y+18))
    s.convert("RGB").save(os.path.join(B,"previews",out),optimize=True)
W=(255,255,255,255); K=(20,20,20,255)
rows=[]
for v in ["full","smile","wordmark","tagline","symbol"]:
    rows.append((f"{v}: colour on white / checker / mono forest on white / white on forest / black on white",
      [(L("logo",v,f"khilauna-{v}-color.png"),W),(L("logo",v,f"khilauna-{v}-color.png"),"checker"),
       (L("logo",v,f"khilauna-{v}-mono-forest.png"),W),(L("logo",v,f"khilauna-{v}-white.png"),FOREST),
       (L("logo",v,f"khilauna-{v}-black.png"),W)]))
sheet(rows,out="01-logo-family.png")
rows=[("proposal (needs your OK): reversed colour on forest / reversed colour on black",
      [(L("proposals","proposal-full-reversed-colour.png"),FOREST),(L("proposals","proposal-full-reversed-colour.png"),K)])]
sheet(rows,cell=(520,240),out="03-proposals.png")
# icons at real size + zoom
names=["favicon-16.png","favicon-32.png","favicon-48.png","apple-touch-icon.png","icon-192.png","icon-512.png","icon-512-maskable.png"]
ims=[L("icons",n) for n in names]
Wd=sum(i.width for i in ims)+20*(len(ims)+1); s=Image.new("RGBA",(Wd,760),(230,230,230,255)); x=20
for i in ims: s.alpha_composite(i,(x,20)); x+=i.width+20
x=20
for n in names[:3]:
    z=L("icons",n).resize((192,192),Image.NEAREST); s.alpha_composite(z,(x,560)); x+=212
d=ImageDraw.Draw(s); d.text((20,545),"16 / 32 / 48 px enlarged (pixels as the browser shows them)",fill=(40,40,40,255))
s.convert("RGB").save(os.path.join(B,"previews","02-icons.png"),optimize=True)
# header mock
s=Image.new("RGBA",(1100,330),(255,255,255,255)); d=ImageDraw.Draw(s)
d.rectangle([0,0,1100,80],fill=(255,255,255,255)); d.line([0,80,1100,80],fill=(220,220,220,255))
wm=L("logo","full","khilauna-full-color-600w.png"); wm=fit(wm,155,72); s.alpha_composite(wm,(24,(80-wm.height)//2))
d.text((260,32),"desktop header: full logo, 72 px tall",fill=(90,90,90,255))
d.rectangle([0,110,390,170],fill=(255,255,255,255),outline=(220,220,220,255))
wm2=fit(wm,104,48); s.alpha_composite(wm2,(16,110+(60-wm2.height)//2)); d.text((170,132),"mobile: 48 px tall",fill=(90,90,90,255))
fl=fit(L("logo","full","khilauna-full-color.png"),276,999); s.alpha_composite(fl,(24,190)); d.text((320,240),"footer: 276 px wide, tagline readable",fill=(90,90,90,255))
d.rectangle([600,100,1100,330],fill=FOREST); fw=fit(L("logo","full","khilauna-full-white.png"),300,999); s.alpha_composite(fw,(640,150))
s.convert("RGB").save(os.path.join(B,"previews","04-header-sizes.png"),optimize=True)
s=Image.new("RGBA",(1200*2+60,1080+40),(230,230,230,255))
s.alpha_composite(fit(L("social","og-image-1200x630.png"),1200,630),(20,20))
s.alpha_composite(fit(L("social","avatar-icon-1080.png"),540,540),(1240,20))
s.alpha_composite(fit(L("social","avatar-full-logo-1080.png"),540,540),(1240+560,20))
s.alpha_composite(fit(L("social","x-header-1500x500.png"),1200,400),(20,680))
s.convert("RGB").save(os.path.join(B,"previews","05-social.png"),optimize=True)
