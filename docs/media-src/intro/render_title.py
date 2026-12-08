import numpy as np, sys, os
from PIL import Image, ImageDraw, ImageFont, ImageFilter
import os as _os; src=_os.environ.get('SRC','/tmp/intro-frames/full/'); dst=_os.environ.get('DST','/tmp/intro-work/out/'); os.makedirs(dst,exist_ok=True)
TEXT=sys.argv[1] if len(sys.argv)>1 else 'Plumber PHP'
COLOR=np.array([54,65,84],float); BG=236.0
X0,X1,Y0,Y1=500,1200,250,373          # title box (slogan starts at y=376)

def erode(m,r): return np.asarray(Image.fromarray((m*255).astype(np.uint8)).filter(ImageFilter.MinFilter(2*r+1)))>127
def dilate(m,r): return np.asarray(Image.fromarray((m*255).astype(np.uint8)).filter(ImageFilter.MaxFilter(2*r+1)))>127

# original geometry from the last frame
last=np.asarray(Image.open(src+'097.png').convert('RGB')).astype(float)
tm=last[Y0:Y1,X0:X1].mean(2)<150
rows=tm.sum(1); cols=np.nonzero(tm.any(0))[0]
top=np.nonzero(rows)[0][0]+Y0
base=np.nonzero(rows>0.3*rows.max())[0][-1]+Y0+1
cols=cols[cols>=60]  # skip the character's arm
cx=(cols[0]+cols[-1])/2+X0
print('orig top',top,'baseline',base,'cx',cx)

# font size: ascender height (top of "l" to baseline) matches the original
font_path='/tmp/intro-frames/fonts/Ubuntu-Bold.ttf'
def asc(sz): f=ImageFont.truetype(font_path,sz); return -f.getbbox('l',anchor='ls')[1]
size=min(range(40,200),key=lambda s:abs(asc(s)-(base-top)))
font=ImageFont.truetype(font_path,size)
print('font size',size)
TRACK=-1.5
def text_alpha():
    im=Image.new('L',(1280,720),0); d=ImageDraw.Draw(im)
    widths=[font.getlength(c) for c in TEXT]; total=sum(widths)+TRACK*(len(TEXT)-1)
    x=cx-total/2
    for c,w in zip(TEXT,widths):
        d.text((x,base),c,font=font,fill=255,anchor='ls'); x+=w+TRACK
    return np.asarray(im).astype(float)/255
A=text_alpha()
ys,xs=np.nonzero(A>0); print('new bbox',xs.min(),xs.max(),ys.min(),ys.max())

for n in range(1,98):
    name=f'{n:03d}.png'
    a=np.asarray(Image.open(src+name).convert('RGB')).astype(float)
    if n<45: Image.fromarray(a.astype(np.uint8)).save(dst+name); continue
    r,g,b=a[...,0],a[...,1],a[...,2]; lum=a.mean(2)
    # light scene vs dark code panel, per column (wipe)
    colw=np.clip((np.median(lum[200:250],0)-70)/(230-70),0,1)[None,:]
    char=((r-b>45)&(r>140))|((b-r>55)&(b>110))|(a.max(2)<45)
    char=dilate(erode(char,2),2)                      # drop codec specks, keep the arm and hand
    charz=dilate(char,2)
    box=np.zeros_like(char); box[Y0:Y1,X0:X1]=True
    colbg=np.median(a[200:250],0)[None,:,:]            # per-column background (follows the wipe gradient)
    title=box&(lum<colbg.mean(2)-8)&~charz&(colw>0.5)
    erase=(dilate(title,1)&~char&box)[...,None]
    a=np.where(erase,colbg,a)
    al=(A*colw**2*(~charz))[...,None]
    a=a*(1-al)+COLOR*al
    Image.fromarray(np.clip(a+0.5,0,255).astype(np.uint8)).save(dst+name)
