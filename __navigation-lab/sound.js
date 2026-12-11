import { checkoutDecision } from './sound-policy.js';
const stagingHost = location.hostname === 'localhost' || location.hostname === '127.0.0.1' || /^id-preview--[a-z0-9-]+\.lovable\.app$/.test(location.hostname);
if (!stagingHost) {
  document.body.textContent = 'This isolated experiment is available in Preview only.';
  throw new Error('Staging-only sound experiment: live host refused');
}
const $ = id => document.getElementById(id);
const video = $('player');
const overlay = $('sound-overlay');
const key = 'nc-sound-back-events-v1';
const run = crypto.randomUUID();
let events = [];
try { events = JSON.parse(localStorage.getItem(key) || '[]'); if (!Array.isArray(events)) events = []; } catch { /* storage unavailable */ }
let watcher;
let delivered = 0;
let blobUrl;
let lastSecond = -1;
let initialHistoryLength = history.length;
function snapshot() {
  return { ua: navigator.userAgent, referrer: document.referrer ? new URL(document.referrer).origin + new URL(document.referrer).pathname : '', url: location.origin + location.pathname,
    historyLength: history.length, historyState: history.state, initialHistoryLength,
    activation: { isActive: navigator.userActivation?.isActive, hasBeenActive: navigator.userActivation?.hasBeenActive },
    visibility: document.visibilityState, muted: video.muted, volume: video.volume, paused: video.paused,
    currentTime: video.currentTime, closeWatcherSupport: typeof window.CloseWatcher === 'function', closeWatcherActive: !!watcher, delivered };
}
function log(type, detail = {}) {
  events.push({ at: new Date().toISOString(), run, type, detail, state: snapshot() });
  events = events.slice(-600);
  try { localStorage.setItem(key, JSON.stringify(events)); } catch { $('export-status').textContent = 'Local storage unavailable. Copy or screenshot this log before leaving.'; }
  render();
}
function render() {
  $('runtime').replaceChildren();
  const state = snapshot();
  for (const [label, value] of Object.entries(state)) {
    const dt = document.createElement('dt'); dt.textContent = label;
    const dd = document.createElement('dd'); dd.textContent = typeof value === 'object' ? JSON.stringify(value) : String(value);
    $('runtime').append(dt, dd);
  }
  $('sound-events').replaceChildren(...events.slice(-50).reverse().map(event => {
    const li = document.createElement('li'); li.textContent = `${event.at} ${event.type} ${JSON.stringify(event.detail)} · history=${event.state.historyLength} · muted=${event.state.muted}`; return li;
  }));
}
function updateOverlay() {
  overlay.hidden = !video.src || !video.muted;
  overlay.textContent = video.paused ? 'ভিডিওটি চালু করতে এবং শব্দ শুনতে এখানে ক্লিক করুন।' : 'আপনার ভিডিওটি চালু হয়েছে। ভিডিওর শব্দ শুনতে এখানে ক্লিক করুন।';
}
async function autoplay(source) {
  if (blobUrl) URL.revokeObjectURL(blobUrl);
  blobUrl = URL.createObjectURL(source); video.src = blobUrl; video.muted = true;
  log('autoplay.attempt');
  try { await video.play(); log('autoplay.resolved'); $('playback-status').textContent = 'Playing muted'; }
  catch (error) { log('autoplay.rejected', { name: error.name }); $('playback-status').textContent = 'Autoplay blocked — playback remains paused.'; }
  updateOverlay();
}
overlay.addEventListener('click', async event => {
  if (!event.isTrusted) return;
  video.muted = false; if (video.volume === 0) video.volume = 1;
  try { await video.play(); log('overlay.unmuted-playing'); $('playback-status').textContent = 'Playing with sound'; }
  catch (error) { log('overlay.play-rejected', { name: error.name }); $('playback-status').textContent = 'Playback failed. Use the video controls.'; }
  updateOverlay();
});
function mediaDB() {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open('nc-staging-sound-video', 1);
    request.onupgradeneeded = () => request.result.createObjectStore('media');
    request.onsuccess = () => resolve(request.result); request.onerror = () => reject(request.error);
  });
}
async function storedVideo(file) {
  const db = await mediaDB();
  try { return await new Promise((resolve, reject) => {
    const tx = db.transaction('media', file ? 'readwrite' : 'readonly');
    const request = file ? tx.objectStore('media').put(file, 'video') : tx.objectStore('media').get('video');
    tx.oncomplete = () => resolve(file || request.result); tx.onerror = () => reject(tx.error);
  }); } finally { db.close(); }
}
$('video-file').addEventListener('change', async () => {
  const file = $('video-file').files?.[0]; if (!file) return;
  try { await storedVideo(file); log('media.saved-locally'); } catch { log('media.persistence-failed'); }
  await autoplay(file);
});
for (const type of ['play', 'playing', 'pause', 'volumechange', 'ended', 'error', 'seeking', 'seeked', 'loadedmetadata']) {
  video.addEventListener(type, () => { log(`video.${type}`); updateOverlay(); });
}
video.addEventListener('timeupdate', () => {
  const second = Math.floor(video.currentTime / 5); if (second !== lastSecond) { lastSecond = second; log('video.progress'); }
});
document.addEventListener('fullscreenchange', () => log('video.fullscreenchange', { active: !!document.fullscreenElement }));
for (const type of ['pointerdown', 'click', 'keydown']) document.addEventListener(type, event => {
  if (event.isTrusted) log(`interaction.${type}`, { tag: event.target?.tagName });
}, true);
let scrollRecorded = false;
document.addEventListener('scroll', event => { if (!scrollRecorded && event.isTrusted) { scrollRecorded = true; log('interaction.scroll'); } }, { passive: true });
function backSignal(event, source) {
  log('back.signal', { source, isTrusted: event.isTrusted });
  const decision = checkoutDecision(event, location.origin);
  log('checkout.navigation-blocked', decision);
  $('playback-status').textContent = 'Back signal received. Existing checkout entry blocked to prevent backend/tracking requests.';
}
if (typeof window.CloseWatcher === 'function') {
  try {
    watcher = new window.CloseWatcher();
    watcher.addEventListener('cancel', event => log('closewatcher.cancel', { isTrusted: event.isTrusted, cancelable: event.cancelable }));
    watcher.addEventListener('close', event => { watcher = undefined; delivered++; log('closewatcher.close', { isTrusted: event.isTrusted }); backSignal(event, 'closewatcher'); });
  } catch (error) { log('closewatcher.construct-failed', { name: error.name }); }
}
window.addEventListener('popstate', event => { log('popstate', { state: event.state, isTrusted: event.isTrusted }); backSignal(event, 'popstate'); });
for (const type of ['pageshow', 'pagehide']) window.addEventListener(type, event => log(type, { persisted: event.persisted, isTrusted: event.isTrusted }));
document.addEventListener('visibilitychange', () => log('visibilitychange'));
window.navigation?.addEventListener('navigate', event => log('navigation.navigate', { navigationType: event.navigationType, canIntercept: event.canIntercept, sameDocument: event.destination.sameDocument, destination: new URL(event.destination.url).pathname, isTrusted: event.isTrusted }));
window.navigation?.addEventListener('navigatesuccess', () => log('navigation.success'));
window.navigation?.addEventListener('navigateerror', () => log('navigation.error'));
$('like').addEventListener('click', () => { const liked = $('like').getAttribute('aria-pressed') !== 'true'; $('like').setAttribute('aria-pressed', String(liked)); $('like').textContent = liked ? '♥ Liked' : '♡ Like'; log('social.like', { liked }); });
$('comment-toggle').addEventListener('click', () => { $('comment-panel').hidden = !$('comment-panel').hidden; $('comment-toggle').setAttribute('aria-expanded', String(!$('comment-panel').hidden)); });
$('comment-form').addEventListener('submit', event => {
  event.preventDefault(); const text = $('comment-text').value.trim(); if (!text) return;
  const li = document.createElement('li'); li.textContent = text; $('comments').append(li); $('comment-text').value = ''; log('social.comment-local');
});
const safeLink = () => location.origin + location.pathname;
$('share').addEventListener('click', async () => {
  try { if (navigator.share) await navigator.share({ title: 'Natural Care staging video test', url: safeLink() });
    else { await navigator.clipboard.writeText(safeLink()); $('social-status').textContent = 'Test link copied (shared-preview access is not included).'; }
    log('social.share');
  } catch (error) { $('social-status').textContent = 'Share unavailable or cancelled. Copy the page address manually.'; log('social.share-unavailable', { name: error.name }); }
});
const json = () => JSON.stringify({ schema: 1, events }, null, 2);
$('show-report').addEventListener('click', () => { $('report').hidden = false; $('report').value = json(); $('report').select(); });
$('copy-report').addEventListener('click', async () => {
  try { await navigator.clipboard.writeText(json()); $('export-status').textContent = 'Copied'; }
  catch { $('report').hidden = false; $('report').value = json(); $('report').select(); $('export-status').textContent = 'Clipboard blocked. Select and copy the visible JSON, or take screenshots.'; }
});
$('download-report').addEventListener('click', () => {
  const url = URL.createObjectURL(new Blob([json()], { type: 'application/json' })); const a = document.createElement('a'); a.href = url; a.download = 'natural-care-sound-back.json'; a.click(); setTimeout(() => URL.revokeObjectURL(url), 3000);
  $('export-status').textContent = 'Download requested. If Facebook blocks it, use Show JSON or screenshots.';
});
log('init', { navigationType: performance.getEntriesByType('navigation')[0]?.type, navigationApiSupport: !!window.navigation });
storedVideo().then(file => { if (file) return autoplay(file); log('media.awaiting-local-file'); }).catch(() => log('media.storage-unavailable'));