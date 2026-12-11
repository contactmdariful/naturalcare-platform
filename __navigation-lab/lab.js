const PREFIX = '/__navigation-lab/';
const LOG_KEY = 'nc-navigation-lab-events-v1';
const MAX_EVENTS = 1200;
const MODES = {
  observe: ['Lifecycle only', 'No guard and no synthetic history. Establish the untouched external-entry baseline.'],
  closewatcher: ['CloseWatcher only', 'Arm CloseWatcher on load. Actual close events advance Video to Checkout; Checkout re-arms only after a delivered close event. No history fallback.'],
  navigation: ['Navigation API only', 'Observe navigate events and intercept only cancellable same-document traverse events where canIntercept is true. No synthetic history seed; cross-document/native browser exits may be unobservable or uninterceptable.'],
  history: ['One gesture-created history entry', 'Only a genuine tap on “Arm one history entry” adds one same-URL entry. The first popstate consumes it. It is never re-pushed; subsequent Back is not protected.'],
  href: ['Real document: location.href', 'Manual next stage uses real document navigation. This adds ordinary history, not Back protection.'],
  replace: ['Real document: location.replace', 'Manual next stage replaces the document entry. It does not intercept device Back.'],
  reload: ['Real document: reload', 'Manual next stage saves the next local stage and reloads once. Lifecycle logging never triggers reload or a Back loop.'],
  fbtestA: ['TEST A — entry on load, no interaction', 'Exactly one same-URL history entry is pushed immediately on load, before any tap. The first popstate consumes it (shows Checkout). Never re-pushed. No CloseWatcher is armed so it cannot consume Back first.'],
  fbtestB: ['TEST B — entry after first genuine interaction', 'Nothing is pushed on load. Exactly one same-URL history entry is pushed right after your first genuine tap anywhere on the page. The first popstate consumes it (shows Checkout). Never re-pushed. No CloseWatcher is armed.'],
  reloadpoc: ['RELOAD POC — Video Back → Checkout, Checkout Back → reload', 'Video: a delivered Back signal (CloseWatcher close, or popstate of one tap-created entry) opens checkout.html. Checkout: each delivered Back signal reloads the same Checkout URL; fields are not kept. Simulated success replaces to thanks.html and releases everything. If the browser never delivers a Back signal, nothing here can run — that is what this test measures.'],
  docchain: ['DOC CHAIN — separate documents, no pushState, no CloseWatcher', 'Bootstrap document (index.html) opens video.html with a real document navigation. If device Back returns to the bootstrap document, it records that and opens checkout.html. Back from checkout returns to the bootstrap, which reopens checkout (capped at 30, once per return). Simulated success replaces checkout with thanks.html and stops the chain. start=auto navigates without a tap; start=tap waits for your tap.'],
  bridge: ['One document bridge', 'Replace Video with Checkout once, then use location.href to Video once. Browsers may coalesce these pre-load navigations instead of retaining Checkout. Measure the actual Back destination; no recurring redirects or Checkout trap.']
};
const $ = id => document.getElementById(id);
const params = new URLSearchParams(location.search);
const mode = Object.hasOwn(MODES, params.get('mode')) ? params.get('mode') : null;
const documentKey = `nc-navigation-lab-document-${mode}-${location.pathname}`;
let restoredId;
try {
  if (['reload', 'back_forward'].includes(performance.getEntriesByType('navigation')[0]?.type)) {
    restoredId = sessionStorage.getItem(documentKey);
  }
} catch { /* Local storage status below reports the durable log separately. */ }
const id = (params.get('run') || restoredId)?.match(/^[a-z0-9-]{1,80}$/i)?.[0] || crypto.randomUUID();
try { sessionStorage.setItem(documentKey, id); } catch { /* No navigation mutation for baseline runs. */ }
const runKey = `nc-navigation-lab-run-${id}`;
let storageOK = true;
function read(key, fallback) { try { return JSON.parse(localStorage.getItem(key) || 'null') ?? fallback; } catch { storageOK = false; return fallback; } }
function save(key, value) { try { localStorage.setItem(key, JSON.stringify(value)); } catch { storageOK = false; } }
let events = read(LOG_KEY, []);
if (!Array.isArray(events)) events = [];
let run = read(runKey, { phase: 'video', form: {}, delivered: 0, completed: false, historyArmed: false, bridgeDone: false });
let phase = location.pathname.endsWith('checkout.html') ? 'checkout' : location.pathname.endsWith('thanks.html') ? 'thanks' : (mode === 'reload' || restoredId) ? run.phase : 'video';
if (run.completed && mode) phase = 'thanks';
let watcher;
let active = false;
let beforeUnloadInstalled = false;
const navigationAPI = window.navigation;
const FB_TEST = mode === 'fbtestA' || mode === 'fbtestB';
function pushOneTestEntry(trigger, event) {
  if (!FB_TEST || run.historyArmed || run.consumed || run.completed || phase !== 'video') { log('fbtest.push.skipped', { test: mode, trigger, armed: run.historyArmed, consumed: !!run.consumed }); return; }
  const before = { historyLength: history.length, historyState: safe(history.state), activation: { isActive: navigator.userActivation?.isActive ?? null, hasBeenActive: navigator.userActivation?.hasBeenActive ?? null }, eventTrusted: event ? event.isTrusted : null };
  history.pushState({ navigationLab: true, run: id, guard: mode, single: true }, '', location.href);
  run.historyArmed = true; persist();
  const after = { historyLength: history.length, historyState: safe(history.state), activation: { isActive: navigator.userActivation?.isActive ?? null, hasBeenActive: navigator.userActivation?.hasBeenActive ?? null } };
  log('fbtest.entryCreated', { test: mode, trigger, before, after }); renderPhase();
}
const cleanURL = value => { try { const url = new URL(value); return url.origin + url.pathname; } catch { return value ? '[unparseable]' : ''; } };
function safe(value) {
  try { return JSON.parse(JSON.stringify(value, (key, item) => /token|password|phone|mobile|email|name|form/i.test(key) ? '[redacted]' : item)); }
  catch { return '[not serializable]'; }
}
function snapshot() {
  const perf = performance.getEntriesByType('navigation')[0];
  return {
    url: cleanURL(location.href), query: { mode, run: id, stage: location.hash.slice(1) }, referrer: cleanURL(document.referrer),
    historyLength: history.length, historyState: safe(history.state), phase, visibility: document.visibilityState,
    activation: { isActive: navigator.userActivation?.isActive ?? null, hasBeenActive: navigator.userActivation?.hasBeenActive ?? null },
    closeWatcherSupported: typeof window.CloseWatcher === 'function', closeWatcherActive: active,
    closeEventsDeliveredThisRun: run.delivered, navigationAPISupported: !!navigationAPI,
    navigationEntry: navigationAPI?.currentEntry ? { index: navigationAPI.currentEntry.index, key: navigationAPI.currentEntry.key, sameDocument: navigationAPI.currentEntry.sameDocument } : null,
    openerPresent: !!window.opener,
    navigationTiming: perf ? { type: perf.type, redirectCount: perf.redirectCount, startTime: perf.startTime, duration: perf.duration, domInteractive: perf.domInteractive, activationStart: perf.activationStart, deliveryType: perf.deliveryType } : null,
    performanceTimeOrigin: performance.timeOrigin
  };
}
function log(event, detail = {}) {
  // Merge the latest durable log when an older document is restored from BFCache.
  events = read(LOG_KEY, events);
  if (!Array.isArray(events)) events = [];
  events.push({ time: new Date().toISOString(), elapsedMs: Math.round(performance.now()), run: id, mode: mode || 'menu', event, detail: safe(detail), snapshot: snapshot() });
  events = events.slice(-MAX_EVENTS);
  save(LOG_KEY, events);
  renderEvidence();
}
function renderEvidence() {
  $('storage-status').textContent = storageOK ? `${events.length}/${MAX_EVENTS} events saved locally` : 'Storage unavailable — download before leaving';
  $('events').replaceChildren(...events.slice(-100).reverse().map(event => {
    const item = document.createElement('li'); const title = document.createElement('strong');
    title.textContent = `${event.time} · ${event.mode} · ${event.event}`;
    item.append(title, document.createElement('br'), JSON.stringify({ detail: event.detail, snapshot: event.snapshot })); return item;
  }));
  const data = snapshot();
  const ua = navigator.userAgent;
  const fields = {
    'Browser user agent': ua,
    'Facebook / WebView hints': JSON.stringify({ facebookHint: /FBAN|FBAV|FB_IAB/i.test(ua), webViewHint: /; wv\)|\bwv\b|Version\/4\.0 Chrome\//i.test(ua) || /FB_IAB|FBAN|FBAV/i.test(ua), note: 'user-agent hint only; does not prove native Back delivery', fbVersionHint: ua.match(/FBAV[\/;]([^;\]\s]+)/)?.[1] || null, androidHint: /Android/i.test(ua) }),
    'CloseWatcher support': String(data.closeWatcherSupported),
    'Close event delivery': `${data.closeEventsDeliveredThisRun} actual close event(s) in this run — ${active ? 'armed' : 'not armed'}`,
    'Navigation API support': String(data.navigationAPISupported),
    'Current document': data.url, 'Referrer': data.referrer || '(empty)',
    'History': JSON.stringify({ length: data.historyLength, state: data.historyState }),
    'User activation': JSON.stringify(data.activation),
    'Navigation timing': JSON.stringify(data.navigationTiming),
    'Visibility / opener': `${data.visibility} / ${data.openerPresent}`,
    'Run': id
  };
  $('runtime').replaceChildren(...Object.entries(fields).flatMap(([key, value]) => { const dt = document.createElement('dt'); dt.textContent = key; const dd = document.createElement('dd'); dd.textContent = value; return [dt, dd]; }));
}
const KEY_EVENTS = ['document.initialized', 'fbtest.start', 'interaction.pointerdown', 'fbtest.entryCreated', 'fbtest.push.skipped', 'popstate', 'fbtest.entryConsumed', 'visibilitychange', 'pagehide', 'pageshow', 'beforeunload'];
function renderTimeline() {
  const previous = events.filter(e => e.mode === mode && e.run !== id);
  const lastRun = previous.at(-1)?.run; if (!lastRun) return;
  const runEvents = events.filter(e => e.run === lastRun && KEY_EVENTS.includes(e.event));
  const has = name => runEvents.some(e => e.event === name);
  const created = runEvents.find(e => e.event === 'fbtest.entryCreated');
  const lines = runEvents.map(e => {
    let extra = `len=${e.snapshot.historyLength} state=${e.snapshot.historyState ? JSON.stringify(e.snapshot.historyState.guard ?? e.snapshot.historyState) : 'null'} act=${e.snapshot.activation.isActive ? 'active' : 'inactive'}/${e.snapshot.activation.hasBeenActive ? 'hasBeen' : 'never'}`;
    if (e.event === 'fbtest.entryCreated') extra = `len ${e.detail.before.historyLength}→${e.detail.after.historyLength}, activation before=${e.detail.before.activation.isActive ? 'active' : 'inactive'}, trigger=${e.detail.trigger}`;
    if (e.event === 'visibilitychange') extra += ` vis=${e.snapshot.visibility}`;
    if (e.event === 'pagehide' || e.event === 'pageshow') extra += ` persisted=${e.detail.persisted}`;
    return `+${e.elapsedMs}ms ${e.event} · ${extra}`;
  });
  lines.push(`SUMMARY: entry created=${!!created} · popstate received=${has('popstate')} · pagehide received=${has('pagehide')} · hidden received=${runEvents.some(e => e.event === 'visibilitychange' && e.snapshot.visibility === 'hidden')}`);
  $('timeline').replaceChildren(...lines.map(text => { const li = document.createElement('li'); li.textContent = text; return li; }));
  $('timeline-box').hidden = false;
}
function persist() { run.phase = phase; save(runKey, run); }
function release() { watcher?.destroy(); watcher = undefined; active = false; if (beforeUnloadInstalled) { window.removeEventListener('beforeunload', onBeforeUnload); beforeUnloadInstalled = false; } }
function renderPhase() {
  $('phase').textContent = `${phase === 'video' ? '01' : phase === 'checkout' ? '02' : '03'} / ${phase.toUpperCase()}`;
  for (const stage of ['video', 'checkout', 'thanks']) $(`${stage}-stage`).hidden = phase !== stage;
  $('advance').hidden = phase === 'thanks';
  $('advance').textContent = mode === 'history' && !run.historyArmed ? 'Arm one history entry' : 'Manual next stage';
  if (FB_TEST) { $('guard-status').textContent = phase === 'thanks' ? 'Released' : run.historyArmed ? `${mode === 'fbtestA' ? 'TEST A' : 'TEST B'}: one entry created — now press device Back` : run.consumed ? 'Entry consumed by Back — not re-pushed' : mode === 'fbtestB' ? 'TEST B: tap anywhere once to create the entry' : 'TEST A: entry pending'; return; }
  $('guard-status').textContent = phase === 'thanks' ? 'Released · simulated completion only' : active ? 'CloseWatcher armed — waiting for actual event' : mode === 'history' && run.historyArmed ? 'One entry armed; no automatic re-arm' : 'No proven native Back interception';
}
function setPhase(next, reason) {
  phase = next; if (next === 'thanks') { run.completed = true; release(); }
  persist(); renderPhase(); log('stage.changed', { reason, next });
}
function armWatcher() {
  if (mode !== 'closewatcher' || phase === 'thanks') return;
  if (typeof window.CloseWatcher !== 'function') { log('guard.unsupported'); return; }
  try {
    watcher = new window.CloseWatcher(); active = true;
    watcher.addEventListener('cancel', event => log('closewatcher.cancel', { cancelable: event.cancelable, defaultPrevented: event.defaultPrevented }));
    watcher.addEventListener('close', () => {
      active = false; run.delivered += 1; persist(); log('closewatcher.close', { deliveryConfirmed: true });
      setPhase('checkout', 'actual CloseWatcher close'); armWatcher();
    });
    log('guard.initialized', { kind: 'CloseWatcher', initMs: performance.now(), supportIsNotDelivery: true }); renderPhase();
  } catch (error) { log('guard.error', { message: String(error) }); }
}
function target(stage, extra = {}) {
  const url = new URL(`${PREFIX}${stage}.html`, location.origin);
  url.search = new URLSearchParams({ mode, run: id, ...extra }).toString(); return url.href;
}
function go(next) {
  if (next === 'thanks') { run.completed = true; release(); }
  persist(); log('manual.navigation', { next, strategy: mode });
  if (['href', 'bridge'].includes(mode)) { location.href = target(next); return; }
  if (mode === 'replace') { location.replace(target(next)); return; }
  if (mode === 'reload') { setPhase(next, 'single explicit reload'); location.reload(); return; }
  if (mode === 'navigation' && navigationAPI) { navigationAPI.navigate(`#${next}`); return; }
  setPhase(next, 'manual control');
}
// Instrument only this isolated document; the store/router never loads.
for (const method of ['pushState', 'replaceState', 'back', 'forward', 'go']) {
  const original = history[method].bind(history);
  history[method] = (...args) => { log(`history.${method}.before`, { argumentCount: args.length }); try { const result = original(...args); log(`history.${method}.after`); return result; } catch (error) { log(`history.${method}.error`, { message: String(error) }); throw error; } };
}
window.addEventListener('popstate', event => {
  log('popstate', { state: event.state, backDirectionNotGuaranteed: true });
  if (FB_TEST && run.historyArmed && phase !== 'thanks') { run.historyArmed = false; run.consumed = true; log('fbtest.entryConsumed', { test: mode }); setPhase('checkout', 'single test entry consumed'); return; }
  if (mode === 'history' && run.historyArmed && phase !== 'thanks') { run.historyArmed = false; setPhase('checkout', 'one entry consumed'); }
});
for (const type of ['pageshow', 'pagehide']) window.addEventListener(type, event => {
  if (type === 'pageshow') {
    // A restored document may hold an old in-memory run after another document completed it.
    run = read(runKey, run);
    if (run.completed && mode) { phase = 'thanks'; release(); renderPhase(); }
    else if (event.persisted && mode === 'closewatcher') { release(); armWatcher(); }
  }
  persist(); log(type, { persisted: event.persisted });
});
document.addEventListener('visibilitychange', () => { persist(); log('visibilitychange'); });
window.addEventListener('hashchange', () => log('hashchange'));
window.addEventListener('error', event => log('script.error', { message: event.message }));
document.addEventListener('pointerdown', () => log('interaction.pointerdown'), { passive: true });
document.addEventListener('focusin', event => log('interaction.focus', { element: event.target.tagName }));
document.addEventListener('focusout', event => log('interaction.blur', { element: event.target.tagName }));
function onBeforeUnload() { persist(); log('beforeunload'); }
// No preventDefault / dialog. Only the baseline uses this to avoid changing BFCache eligibility in other experiments.
if (mode === 'observe') { window.addEventListener('beforeunload', onBeforeUnload); beforeUnloadInstalled = true; }
if (navigationAPI) {
  navigationAPI.addEventListener('navigate', event => {
    log('navigation.navigate', { navigationType: event.navigationType, canIntercept: event.canIntercept, cancelable: event.cancelable, userInitiated: event.userInitiated, destination: { url: cleanURL(event.destination.url), sameDocument: event.destination.sameDocument, index: event.destination.index }, hashChange: event.hashChange });
    if (mode === 'navigation' && phase !== 'thanks' && event.navigationType === 'traverse' && event.canIntercept && event.cancelable && event.destination.sameDocument) {
      event.intercept({ handler: async () => setPhase('checkout', 'Navigation API same-document traverse') }); log('navigation.intercept.requested');
    }
  });
  navigationAPI.addEventListener('currententrychange', event => { log('navigation.currententrychange', { navigationType: event.navigationType }); if (mode === 'navigation') { const next = location.hash.slice(1); if (['video', 'checkout', 'thanks'].includes(next)) setPhase(next, 'Navigation API entry'); } });
  for (const type of ['navigatesuccess', 'navigateerror']) navigationAPI.addEventListener(type, () => log(`navigation.${type}`));
}
$('chooser').hidden = !!mode; $('experiment').hidden = !mode;
if (mode) {
  $('mode-title').textContent = MODES[mode][0]; $('mode-description').textContent = MODES[mode][1];
  for (const [field, element] of [['name', 'test-name'], ['mobile', 'test-mobile']]) {
    $(element).value = run.form?.[field] || '';
    $(element).addEventListener('input', () => { run.form = { ...run.form, [field]: $(element).value }; persist(); });
  }
  $('advance').addEventListener('click', event => {
    if (mode === 'history' && !run.historyArmed && phase === 'video') {
      if (!event.isTrusted || !navigator.userActivation?.isActive) { log('history.arm.denied'); return; }
      history.pushState({ navigationLab: true, run: id, guard: 'single-consumable' }, '', location.href); run.historyArmed = true; persist(); renderPhase(); log('guard.initialized', { kind: 'single history entry', initMs: performance.now() }); return;
    }
    go(phase === 'video' ? 'checkout' : 'thanks');
  });
  $('simulate').addEventListener('click', () => { log('completion.simulated', { backendContacted: false, realOrderCreated: false }); go('thanks'); });
  $('mark-back').addEventListener('click', () => log('deviceBack.intentMarker', { notProofOfNativeAction: true }));
  renderPhase();
}
for (const [key, [title, description]] of Object.entries(MODES)) {
  const link = document.createElement('a'); link.className = 'experiment-link'; link.href = `${PREFIX}video.html?mode=${key}`;
  const strong = document.createElement('strong'); strong.textContent = title; const small = document.createElement('small'); small.textContent = description; link.append(strong, small); $('experiments').append(link);
}
function exportData() { return JSON.stringify({ schema: 1, exportedAt: new Date().toISOString(), environment: 'isolated preview only', notice: 'Native Android Back not inferred from desktop events. No backend requests. Form values excluded.', events }, null, 2); }
$('export').addEventListener('click', () => { const url = URL.createObjectURL(new Blob([exportData()], { type: 'application/json' })); const link = document.createElement('a'); link.href = url; link.download = 'natural-care-navigation-results.json'; link.click(); setTimeout(() => URL.revokeObjectURL(url), 1000); });
$('copy').addEventListener('click', async () => { try { await navigator.clipboard.writeText(exportData()); $('copy').textContent = 'Copied'; } catch { $('copy').textContent = 'Copy unavailable — download JSON'; } });
$('clear').addEventListener('click', () => { if (!confirm('Clear only Navigation Lab results and test form data on this device?')) return; try { for (const key of Object.keys(localStorage)) if (key.startsWith('nc-navigation-lab-')) localStorage.removeItem(key); } catch { storageOK = false; } events = []; run.form = {}; for (const element of ['test-name', 'test-mobile']) $(element).value = ''; log('logs.cleared'); });
log('document.initialized', { userAgent: navigator.userAgent, platform: navigator.platform, language: navigator.language, guardInitPending: mode === 'closewatcher', beforeUnloadObserver: beforeUnloadInstalled, router: 'none — standalone document', queryValuesRedactedExceptExperiment: true });
if (mode === 'closewatcher') armWatcher();
if (FB_TEST) {
  document.title = `${mode === 'fbtestA' ? 'TEST A' : 'TEST B'} · Navigation Lab`;
  log('fbtest.start', { test: mode, initialHistoryLength: history.length, initialHistoryState: safe(history.state), closeWatcherArmed: false, closeWatcherSupported: typeof window.CloseWatcher === 'function' });
  if (mode === 'fbtestA') pushOneTestEntry('page load (no interaction)');
  else { const onFirst = event => { if (!event.isTrusted) return; document.removeEventListener('pointerup', onFirst, true); document.removeEventListener('click', onFirst, true); pushOneTestEntry(`first genuine ${event.type}`, event); }; document.addEventListener('pointerup', onFirst, true); document.addEventListener('click', onFirst, true); }
  renderTimeline();
}
if (mode === 'bridge' && !run.completed) {
  if (params.get('bridge') === 'seed' && !run.bridgeDone) { run.bridgeDone = true; persist(); log('bridge.secondLeg'); location.href = target('video'); }
  else if (!run.bridgeDone && phase === 'video') { log('bridge.firstLeg'); location.replace(target('checkout', { bridge: 'seed' })); }
}

// ---- Reload PoC: independent of every other mode ----
if (mode === 'reloadpoc') {
  const stage = location.pathname.endsWith('checkout.html') ? 'checkout' : location.pathname.endsWith('thanks.html') ? 'thanks' : 'video';
  const reloadCount = Number(sessionStorage.getItem(`nc-navigation-lab-pocreloads-${id}`) || 0);
  phase = stage; renderPhase();
  for (const f of ['test-name', 'test-mobile']) $(f).value = '';
  $('advance').hidden = true;
  let handled = false, pocWatcher, submitting = false;
  const status = text => { $('guard-status').textContent = `RELOAD POC · ${stage.toUpperCase()} · ${text}`; };
  const onBack = source => {
    if (handled || stage === 'thanks') return; handled = true;
    log('poc.backSignal', { stage, source, reloadsSoFar: reloadCount });
    if (stage === 'video') { log('poc.navigate', { to: 'checkout' }); location.href = target('checkout'); return; }
    sessionStorage.setItem(`nc-navigation-lab-pocreloads-${id}`, String(reloadCount + 1));
    log('poc.reload', { reloadNumber: reloadCount + 1 }); location.reload();
  };
  if (stage !== 'thanks') {
    if (typeof window.CloseWatcher === 'function') {
      try { pocWatcher = new window.CloseWatcher(); pocWatcher.addEventListener('close', () => { run.delivered += 1; persist(); log('closewatcher.close', { stage, deliveryConfirmed: true }); onBack('CloseWatcher close'); }); log('poc.armed', { kind: 'CloseWatcher', stage }); }
      catch (error) { log('poc.closewatcher.error', { message: String(error) }); }
    } else log('poc.closewatcher.unsupported', { stage });
    window.addEventListener('popstate', event => { if (event.state?.guard === 'reloadpoc-tap') return; if (history.state?.guard !== 'reloadpoc-tap') onBack('popstate of tap-created entry'); });
    const onTap = event => {
      if (!event.isTrusted || history.state?.guard === 'reloadpoc-tap') return;
      document.removeEventListener('pointerup', onTap, true); document.removeEventListener('click', onTap, true);
      const before = history.length; history.pushState({ navigationLab: true, run: id, guard: 'reloadpoc-tap' }, '', location.href);
      log('poc.armed', { kind: 'one tap-created history entry', stage, historyLengthBefore: before, historyLengthAfter: history.length, activation: navigator.userActivation?.isActive ?? null });
    };
    document.addEventListener('pointerup', onTap, true); document.addEventListener('click', onTap, true);
    status(`${pocWatcher ? 'CloseWatcher armed' : 'no CloseWatcher'}; one history entry after first tap · reloads this session: ${reloadCount}`);
  } else { status('released — normal Back'); log('poc.released'); }
  $('simulate').addEventListener('click', event => {
    event.stopImmediatePropagation();
    if (submitting || run.completed) { log('poc.duplicateBlocked'); return; }
    submitting = true; $('simulate').disabled = true; log('poc.submit', { backendContacted: false, simulatedConfirmation: true });
    setTimeout(() => { run.completed = true; persist(); handled = true; pocWatcher?.destroy(); log('poc.confirmed', { realOrderCreated: false }); location.replace(target('thanks')); }, 600);
  }, true);
  log('poc.loaded', { stage, reloadCount, navigationType: performance.getEntriesByType('navigation')[0]?.type });
}

// ---- Document chain: independent; no pushState, no CloseWatcher ----
if (mode === 'docchain') {
  const stage = location.pathname.endsWith('checkout.html') ? 'checkout' : location.pathname.endsWith('thanks.html') ? 'thanks' : location.pathname.endsWith('video.html') ? 'video' : 'bootstrap';
  const start = params.get('start') === 'tap' ? 'tap' : 'auto';
  const chainKey = `nc-navigation-lab-docchain-${id}`;
  const chain = (() => { try { return JSON.parse(sessionStorage.getItem(chainKey) || 'null') || { left: false, returns: 0, completed: false }; } catch { return { left: false, returns: 0, completed: false }; } })();
  const saveChain = () => { try { sessionStorage.setItem(chainKey, JSON.stringify(chain)); } catch { /* logged via storage status */ } };
  const chainTarget = next => { const url = new URL(`${PREFIX}${next}.html`, location.origin); url.search = new URLSearchParams({ mode, run: id, start }).toString(); return url.href; };
  const navType = () => performance.getEntriesByType('navigation')[0]?.type;
  const status = text => { $('guard-status').textContent = `DOC CHAIN (${start}) · ${stage.toUpperCase()} · ${text}`; };
  $('advance').hidden = true; $('mark-back').hidden = true;
  for (const f of ['test-name', 'test-mobile']) $(f).value = '';
  if (stage === 'bootstrap') { $('video-stage').hidden = true; $('phase').textContent = '00 / BOOTSTRAP'; }
  let leaving = false;
  const leave = (next, why) => { if (leaving) { log('docchain.duplicateNavigationBlocked', { next }); return; } leaving = true; chain.left = true; saveChain(); log('docchain.navigate', { from: stage, to: next, why, method: 'location.href (cross-document)', activation: navigator.userActivation?.isActive ?? null }); location.href = chainTarget(next); };
  const onBootstrapShown = how => {
    leaving = false;
    const completed = chain.completed || read(runKey, run).completed;
    if (!chain.left) {
      log('docchain.bootstrap.first', { how, navigationType: navType() });
      if (start === 'auto') { leave('video', 'first load, no tap'); return; }
      status('tap the button to start'); const b = $('advance'); b.hidden = false; b.textContent = 'Start test (opens video.html)';
      b.onclick = event => { event.stopImmediatePropagation(); if (event.isTrusted) leave('video', 'genuine tap'); }; return;
    }
    chain.returns += 1; saveChain();
    log('docchain.returnedToBootstrap', { how, navigationType: navType(), returns: chain.returns, evidence: 'history traversal back to the earlier document (not a synthetic event)' });
    if (completed) { status(`returned after completion (#${chain.returns}) — chain released, Back again to leave`); return; }
    if (chain.returns > 30) { status('cap of 30 returns reached — chain stopped'); log('docchain.capReached'); return; }
    status(`returned via Back (#${chain.returns}) — reopening checkout`); leave('checkout', 'returned to bootstrap');
  };
  if (stage === 'bootstrap') {
    onBootstrapShown(navType() === 'back_forward' ? 'fresh load from history (back_forward)' : 'load');
    window.addEventListener('pageshow', event => { if (event.persisted) onBootstrapShown('BFCache restore (pageshow persisted)'); });
  } else if (stage === 'thanks') { status('released — normal Back'); log('docchain.released'); }
  else status(`history.length=${history.length} · press device Back (returns so far: ${chain.returns})`);
  $('simulate').addEventListener('click', event => {
    event.stopImmediatePropagation();
    if (chain.completed) { log('docchain.duplicateSubmitBlocked'); return; }
    chain.completed = true; saveChain(); run.completed = true; persist(); $('simulate').disabled = true;
    log('docchain.submit', { backendContacted: false, simulatedConfirmation: true }); location.replace(chainTarget('thanks'));
  }, true);
  log('docchain.loaded', { stage, start, navigationType: navType(), historyLength: history.length, referrer: cleanURL(document.referrer) });
}
