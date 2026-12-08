from PIL import Image
g=Image.open('guy.png')
import numpy as np
a=np.asarray(g)[...,3]
# head: rows down to the beard's bottom (~285), columns where the head is
box=(118,0,418,300)
face=g.crop(box)
R='/Users/nandordudas/Developer/code/github/nandordudas/plumber/docs/public/'
face.resize((256,256),Image.LANCZOS).save(R+'logo-mark.png',optimize=True)
face.resize((64,64),Image.LANCZOS).save(R+'favicon.png',optimize=True)
bg=Image.new('RGBA',(180,180),(238,241,246,255)); f=face.resize((172,172),Image.LANCZOS); bg.alpha_composite(f,(4,8))
bg.convert('RGB').save(R+'apple-touch-icon.png',optimize=True)
g.save(R+'logo.png',optimize=True)
