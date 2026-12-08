import numpy as np, os, shutil
from PIL import Image, ImageDraw, ImageFont, ImageFilter
from scipy import ndimage as nd
src='/tmp/intro-frames/full/'; dst='/tmp/intro-work/stage1/'; os.makedirs(dst,exist_ok=True)
W,H=1280,720; BG=50.0; PITCH=28.8; TOP=18.0; GX=150; CX=176
RED=(222,44,58); GREEN=(70,186,88)
# measured scroll (px up), every other frame repeats; holds from frame 44
OFF={1:0,2:0,3:12,4:36,5:36,6:70,7:70,8:94,9:118,10:118,11:146,12:146,13:146,14:167,15:167,16:199,17:218,18:240,
     19:262,20:262,21:262,22:301,23:305,24:324,25:356,26:356,27:356,28:390,29:390,30:420,31:420,32:444,33:444,34:472,
     35:494,36:494,37:494,38:494,39:503,40:527,41:527,42:566,43:566,44:578}
lines=open('/tmp/intro-work/code/listing.php').read().rstrip('\n').split('\n')
font=ImageFont.truetype('/tmp/nippo-try/fonts/JetBrainsMono.ttf',20)
try: font.set_variation_by_axes([700])
except Exception as e: print('no variation', e)
CH=int(TOP+PITCH*(len(lines)+1)+H)
def layer(color):
    im=Image.new('L',(W,CH),0); gut=Image.new('L',(W,CH),0)
    d=ImageDraw.Draw(im); dg=ImageDraw.Draw(gut)
    for k,l in enumerate(lines):
        y=TOP+PITCH*k+PITCH*0.72
        dg.text((GX,y),str(k+1),font=font,fill=255,anchor='rs')
        d.text((CX,y),l,font=font,fill=255,anchor='ls')
    a=np.asarray(im).astype(float)/255; g=np.asarray(gut).astype(float)/255*0.45
    glow=np.asarray(im.filter(ImageFilter.GaussianBlur(3))).astype(float)/255*0.5
    alpha=np.clip(np.maximum(np.maximum(a,g),glow),0,1)
    return alpha
A=layer(None)
def code_frame(i,color):
    off=OFF.get(i,578); y0=int(round(off))
    al=A[y0:y0+H][...,None]
    return BG*(1-al)+np.array(color,float)*al

for n in range(1,98):
    name=f'{n:03d}.png'
    a=np.asarray(Image.open(src+name).convert('RGB')).astype(float)
    lum=a.mean(2)
    r,g,b=a[...,0],a[...,1],a[...,2]
    sat0=np.abs(a-a.mean(2,keepdims=True)).max(2)
    # wipe state per column from scene pixels only (dark grey, code, light grey); the character's columns are
    # interpolated from their neighbours
    scene=((sat0<12)&(((lum>38)&(lum<65))|(lum>215)))|((r-g>35)&(b>=g-8)&(g<95))|((g-r>35)&(g-b>15))
    cnt=scene.sum(0); ok=cnt>=60
    med=np.array([np.median(lum[scene[:,x],x]) if ok[x] else 0 for x in range(W)])
    xs=np.arange(W); med=np.interp(xs,xs[ok],med[ok]) if ok.any() else np.full(W,BG)
    med=nd.median_filter(med,size=41,mode='nearest')
    wd=np.clip((200-med)/(200-55),0,1)[None,:,None]   # 1 on the dark code screen, 0 where the light wipe is
    if ((sat0<12)&(lum>215)).mean()<0.03: wd=np.ones_like(wd)   # before the wipe: all code screen
    if n>58 or wd.max()<0.01: shutil.copy(src+name,dst+name); continue
    # by hue, so dim glyph edges count too: code red keeps blue >= green, hair and skin have green well above blue
    red=(r-g>35)&(b>=g-8)&(g<95); green=(g-r>35)&(g-b>15)
    code=red|green
    sat=np.abs(a-a.mean(2,keepdims=True)).max(2)
    bg=(sat<9)&(lum>44)&(lum<57)   # the screen's grey is 47-51; belt and holster are darker
    other=~(code|bg)
    core=nd.binary_opening(other,iterations=2)
    lab,k=nd.label(core)
    if k:
        sizes=nd.sum(core,lab,range(1,k+1)); big=[j+1 for j,s in enumerate(sizes) if s>3000]
        core=np.isin(lab,big)
    body=nd.binary_dilation(core,iterations=1)
    holes,hk=nd.label(nd.binary_fill_holes(body)&~body)
    if hk:
        hs=nd.sum(holes>0,holes,range(1,hk+1)); body|=np.isin(holes,[j+1 for j,s in enumerate(hs) if s<4000])
    keep=body&~nd.binary_dilation(code,iterations=1)
    color=GREEN if n>=48 else RED
    new=code_frame(n,color)
    comp=np.where(keep[...,None],a,new)
    out=a*(1-wd)+comp*wd
    Image.fromarray(np.clip(out+0.5,0,255).astype(np.uint8)).save(dst+name)
print('done', len(lines), 'lines', CH)
