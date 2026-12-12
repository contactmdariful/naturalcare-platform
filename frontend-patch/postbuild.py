"""Run after `npm run build`: python3 postbuild.py <dist>. Preloads the homepage hero image from the HTML so it is requested immediately
instead of after the JS bundle has booted (it was 74% of the mobile LCP)."""
import sys, glob, os, re
dist = sys.argv[1]
hero = [os.path.basename(p) for p in glob.glob(os.path.join(dist, 'assets', 'sladak-hero-*.webp'))]
if not hero:
    print('no hero image found, skipping'); sys.exit(0)
idx = os.path.join(dist, 'index.html')
html = open(idx, encoding='utf-8').read()
if 'data-hero-preload' in html:
    print('already injected'); sys.exit(0)
snippet = ("    <script data-hero-preload>(function(){var p=location.pathname;if(p==='/'||p==='/sl/sladak'){var l=document.createElement('link');"
           "l.rel='preload';l.as='image';l.href='/assets/%s';l.type='image/webp';l.setAttribute('fetchpriority','high');document.head.appendChild(l);}})();</script>\n" % hero[0])
html = html.replace('    <!-- Canonical -->', snippet + '    <!-- Canonical -->', 1)
open(idx, 'w', encoding='utf-8').write(html)
print('injected preload for', hero[0])
