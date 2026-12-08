import numpy as np
from PIL import Image
from scipy import ndimage as nd
B=237.0
a=np.asarray(Image.open('/tmp/intro-frames/full/097.png').convert('RGB')).astype(float)[:, :562]  # title starts at x=564
lum=a.mean(2); sat=np.abs(a-lum[...,None]).max(2)
cand=(lum>215)&(sat<12)
lab,n=nd.label(cand)
edge=set(np.unique(np.concatenate([lab[0],lab[:,0],lab[:,-1]])))-{0}
idx=range(1,n+1); sizes=nd.sum(cand,lab,idx); means=nd.mean(lum,lab,idx)
bg=np.isin(lab,[k for k,s,m in zip(idx,sizes,means) if k in edge or (s>800 and 230<=m<=242)])
bg=nd.binary_opening(bg,iterations=1)|(bg&nd.binary_erosion(bg,iterations=1))
# matte a 4px band next to the background against the known grey
band=nd.binary_dilation(bg,iterations=4)&~bg
al=np.ones(lum.shape); al[bg]=0
d=np.clip((B-lum)/(B-35),0,1)**0.85
al[band]=np.minimum(1,d[band]*1.15)
rgb=a.copy(); m=band&(al>0.02)
rgb[m]=(a[m]-B*(1-al[m,None]))/al[m,None]
# the frame cuts him at the thighs: fade the last 60 px
h=a.shape[0]; fade=np.clip((h-1-np.arange(h))/60,0,1)[:,None]; al=al*fade
ys,xs=np.nonzero(al>0.03)
rgba=np.dstack([rgb.clip(0,255),al*255]).astype(np.uint8)
im=Image.fromarray(rgba,'RGBA').crop((xs.min(),ys.min(),xs.max()+1,ys.max()+1)); im.save('guy.png'); print(im.size)
