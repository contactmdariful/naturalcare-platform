"""Run after `npm run build`: python3 postbuild.py <dist>
1. Per-route LCP image preload straight from the HTML (the SPA otherwise only discovers the hero image after the JS bundle booted: 5-8 s of 'load delay').
2. Self-hosted fonts: inline @font-face + preload the Bengali files; removes the Google Fonts 2-hop chain (a main source of layout shift)."""
import sys, glob, os, re, shutil, json
dist = sys.argv[1]
here = os.path.dirname(os.path.abspath(__file__))
idx = os.path.join(dist, 'index.html')
html = open(idx, encoding='utf-8').read()

# ---- 1. LCP preload map (hashed bundle images are resolved by prefix) -------------------------------------------------------------
def bundled(prefix):
    f = glob.glob(os.path.join(dist, 'assets', prefix + '*.webp'))
    return '/assets/' + os.path.basename(f[0]) if f else None
hero = bundled('sladak-hero-')
routes = {
    '/': hero, '/sl/sladak': hero,
    '/jc/joint-fix-care': '/__l5e/assets-v1/38499ec4-a820-4e38-8c00-d2147cb2e277/joint-fix-hero-product.webp',
    '/jx/joint-fix': '/landing/jointfix-doctor.webp',
    '/lx/ultrahot': '/landing/ultrahot-hero-video-frame.webp', '/gx/ultrahot': '/landing/ultrahot-hero-video-frame.webp',
    '/lx/joint-fix1': '/api/storage/v1/object/public/landing-images/content/7ae699c8-2cf8-42f6-b3b8-e773e794212e/1791478073011-yqqjhw.jpeg',
    '/gx/joint-fix1': '/api/storage/v1/object/public/landing-images/content/7ae699c8-2cf8-42f6-b3b8-e773e794212e/1791478073011-yqqjhw.jpeg',
    '/spin/sladak': '/__l5e/assets-v1/5bf2ecc5-acf4-4d0f-af7e-285168429a7b/spin-celebration.webp',
}
routes = {k: v for k, v in routes.items() if v}
script = ("    <script data-lcp-preload>(function(){var m=%s,u=m[location.pathname.replace(/(.)\\/$/,'$1')];if(u){var l=document.createElement('link');"
          "l.rel='preload';l.as='image';l.href=u;l.setAttribute('fetchpriority','high');document.head.appendChild(l);}})();</script>\n") % json.dumps(routes)

# ---- 2. self-hosted fonts ----------------------------------------------------------------------------------------------------------
fonts_src = os.path.join(here, 'fonts')
fonts_block = ''
if os.path.isdir(fonts_src) and os.path.exists(os.path.join(fonts_src, 'fonts.css')):
    os.makedirs(os.path.join(dist, 'fonts'), exist_ok=True)
    for f in glob.glob(os.path.join(fonts_src, '*.woff2')):
        shutil.copy(f, os.path.join(dist, 'fonts'))
    css = open(os.path.join(fonts_src, 'fonts.css'), encoding='utf-8').read()
    pre = ''.join('    <link rel="preload" href="/fonts/%s" as="font" type="font/woff2" crossorigin />\n' % n
                  for n in ['HindSiliguri-400-bengali.woff2', 'HindSiliguri-700-bengali.woff2'])
    fonts_block = pre + '    <style data-fonts>' + css + '</style>\n'
    html = re.sub(r'\s*<link rel="preconnect" href="https://fonts\.(googleapis|gstatic)\.com"[^>]*/>', '', html)
    html = re.sub(r'\s*<link rel="preload" href="https://fonts\.googleapis\.com/css2[^>]*/>', '', html)
    html = re.sub(r'\s*<noscript><link rel="stylesheet" href="https://fonts\.googleapis\.com[^>]*/></noscript>', '', html)

if 'data-lcp-preload' not in html:
    html = html.replace('    <!-- Canonical -->', script + fonts_block + '    <!-- Canonical -->', 1)
open(idx, 'w', encoding='utf-8').write(html)
print('postbuild ok; routes', len(routes), 'fonts', bool(fonts_block), 'google refs left', html.count('fonts.g'))
