import sys, os; sys.path.insert(0, sys.argv[2])
from PIL import Image, ImageDraw
B=sys.argv[1]
im=Image.open(os.path.join(B,"logo/full/khilauna-full-color.png")).convert("RGBA")
bb=im.getbbox(); logo=im.crop(bb)
# X = height of lowercase "n"/"u" body in the master = 205 px (measured rows 290-494)
X=205; m=X//2
c=Image.new("RGBA",(logo.width+2*m+40,logo.height+2*m+40),(255,255,255,255)); d=ImageDraw.Draw(c)
ox,oy=20+m,20+m
d.rectangle([20,20,c.width-21,c.height-21],fill=(255,236,230,255))
d.rectangle([ox,oy,ox+logo.width,oy+logo.height],fill=(255,255,255,255))
c.alpha_composite(logo,(ox,oy))
d.rectangle([20,20,c.width-21,c.height-21],outline=(254,100,72,255),width=4)
d.rectangle([ox,oy,ox+logo.width,oy+logo.height],outline=(160,160,160,255),width=2)
# X marker on the "n" (right side of wordmark)
xr=ox+logo.width+m//2; ytop=oy+290; d.line([xr,ytop,xr,ytop+X],fill=(254,100,72,255),width=6)
c.convert("RGB").save(os.path.join(B,"previews","06-clear-space.png"),optimize=True)
