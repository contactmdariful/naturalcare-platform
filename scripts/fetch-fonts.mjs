// Downloads the storefront's Google fonts once (same families/weights as index.html) so they can be self-hosted: removes the 2-hop third-party chain.
import fs from 'node:fs';
const url = 'https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;700&family=Noto+Sans+Bengali:wght@600&family=Sora:wght@700;800&family=Manrope:wght@400;500;600;700&display=swap';
const css = await (await fetch(url, { headers: { 'user-agent': 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Mobile Safari/537.36' } })).text();
fs.mkdirSync('frontend-patch/fonts', { recursive: true });
let out = '', n = 0;
for (const block of css.split('/*').slice(1)) {
  const [label, rest] = [block.slice(0, block.indexOf('*/')).trim(), block.slice(block.indexOf('*/') + 2)];
  if (!/bengali|latin$/.test(label)) continue;           // skip cyrillic/vietnamese/latin-ext/devanagari subsets (browser only fetches subsets it needs anyway)
  const m = rest.match(/url\((https:[^)]+\.woff2)\)/); if (!m) continue;
  const fam = rest.match(/font-family: '([^']+)'/)[1].replace(/\s+/g, ''), w = rest.match(/font-weight: ([\d ]+)/)[1].trim().replace(/ /g, '-');
  const name = `${fam}-${w}-${label.replace(/\W+/g, '')}.woff2`;
  fs.writeFileSync(`frontend-patch/fonts/${name}`, Buffer.from(await (await fetch(m[1])).arrayBuffer()));
  out += rest.slice(0, rest.indexOf('}') + 1).replace(m[0], `url(/fonts/${name})`).replace(/\s+/g, ' ').trim().replace(/^/, '') + '\n'; n++;
  console.log('font', name);
}
fs.writeFileSync('frontend-patch/fonts/fonts.css', out);
console.log('css bytes', out.length, 'files', n);
