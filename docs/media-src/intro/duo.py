from PIL import Image
m=Image.open('/Users/nandordudas/Developer/code/github/nandordudas/plumber/docs/public/logo.png').convert('RGBA')
g=Image.open('guy.png')
gh=540; g=g.resize((round(g.width*gh/g.height),gh),Image.LANCZOS)
W=g.width+m.width-60; H=m.height
c=Image.new('RGBA',(W,H),(0,0,0,0))
c.alpha_composite(g,(0,40))
c.alpha_composite(m,(W-m.width,0))
c.save('/Users/nandordudas/Developer/code/github/nandordudas/plumber/docs/public/hero.png',optimize=True); print(c.size)
